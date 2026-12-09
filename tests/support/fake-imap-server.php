<?php
/**
 * Minimal fake IMAP server for the integration tests of the inbox (plain TCP, one client at a time).
 *
 *   php tests/support/fake-imap-server.php <port> <maildir> <statefile> [password] [nomove]
 *
 * Every *.eml file in <maildir> (sorted by name) is one message; its UID is its position + 1. The
 * folder is re-read on every login, so tests can add mails between runs. Flags, moved and expunged
 * messages are written as JSON to <statefile> after every command. Supports CAPABILITY, LOGIN
 * (quoted or literal), AUTHENTICATE XOAUTH2 (initial response or after an empty challenge; the
 * access token must equal [password], a wrong one gets the error challenge), SELECT INBOX, UID SEARCH UNSEEN, UID FETCH (RFC822.SIZE | BODY.PEEK[]),
 * UID STORE, UID MOVE, UID COPY, EXPUNGE, UID EXPUNGE, NOOP and LOGOUT. With "nomove" the server
 * does not announce MOVE and UIDPLUS (COPY + EXPUNGE path of the client).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

// phpcs:disable -- test helper.

[ , $port, $maildir, $statefile ] = $argv + array( null, '1143', '', '' );
$password = $argv[4] ?? 'secret';
$nomove   = ( $argv[5] ?? '' ) === 'nomove';
$user     = 'support@example.com';

$server = stream_socket_server( "tcp://127.0.0.1:$port", $errno, $errstr );
if ( ! $server ) {
	fwrite( STDERR, "listen failed: $errstr\n" );
	exit( 1 );
}
fwrite( STDOUT, "ready\n" );

$state = array(
	'seen'    => array(),
	'deleted' => array(),
	'moved'   => array(),
	'gone'    => array(),
	'logins'  => 0,
	'xoauth2' => array(),
	'log'     => array(),
);
$save  = static function () use ( &$state, $statefile ): void {
	file_put_contents( $statefile, json_encode( $state ) );
};
$save();

$idle_until = time() + 120;
while ( time() < $idle_until ) {
	$conn = @stream_socket_accept( $server, 5 );
	if ( ! $conn ) {
		continue;
	}
	$idle_until = time() + 120;
	stream_set_timeout( $conn, 20 );
	serve( $conn, $maildir, $state, $save, $user, $password, $nomove );
	fclose( $conn );
}

/** Messages of the folder: uid => raw. */
function messages( string $maildir, array $state ): array {
	$files = glob( rtrim( $maildir, '/' ) . '/*.eml' ) ?: array();
	sort( $files );
	$out = array();
	foreach ( $files as $i => $file ) {
		$uid = $i + 1;
		if ( ! in_array( $uid, $state['gone'], true ) ) {
			$out[ $uid ] = (string) file_get_contents( $file );
		}
	}
	return $out;
}

/** Reads one command; literals are inlined. */
function read_command( $conn ): ?string {
	$cmd = '';
	while ( true ) {
		$line = fgets( $conn );
		if ( false === $line ) {
			return null;
		}
		$line = rtrim( $line, "\r\n" );
		if ( preg_match( '/\{(\d+)\}$/', $line, $m ) ) {
			fwrite( $conn, "+ go ahead\r\n" );
			$data = '';
			while ( strlen( $data ) < (int) $m[1] ) {
				$data .= fread( $conn, (int) $m[1] - strlen( $data ) );
			}
			$cmd .= substr( $line, 0, -strlen( $m[0] ) ) . '"' . addcslashes( $data, '"\\' ) . '"';
			continue;
		}
		return $cmd . $line;
	}
}

/** Quoted or atom arguments. */
function args( string $s ): array {
	preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/', $s, $m, PREG_SET_ORDER );
	return array_map( static fn( $x ) => isset( $x[2] ) ? $x[2] : stripcslashes( $x[1] ), $m );
}

function serve( $conn, string $maildir, array &$state, callable $save, string $user, string $password, bool $nomove ): void {
	$w      = static fn( string $s ) => fwrite( $conn, $s . "\r\n" );
	$authed = false;
	$msgs   = array();
	$w( '* OK Fake IMAP ready' );
	while ( null !== ( $cmd = read_command( $conn ) ) ) {
		$state['log'][] = preg_replace( '/^(\S+ (?:LOGIN|AUTHENTICATE XOAUTH2)) .*/i', '$1 ***', $cmd );
		$parts          = explode( ' ', $cmd, 3 );
		$tag            = $parts[0];
		$verb           = strtoupper( $parts[1] ?? '' );
		$rest           = $parts[2] ?? '';
		if ( 'UID' === $verb ) {
			$sub  = explode( ' ', $rest, 2 );
			$verb = 'UID ' . strtoupper( $sub[0] );
			$rest = $sub[1] ?? '';
		}
		switch ( $verb ) {
			case 'CAPABILITY':
				$w( '* CAPABILITY IMAP4rev1 AUTH=XOAUTH2 SASL-IR' . ( $nomove ? '' : ' MOVE UIDPLUS' ) );
				$w( "$tag OK done" );
				break;
			case 'NOOP':
				$w( "$tag OK done" );
				break;
			case 'STARTTLS':
				$w( "$tag BAD not supported" );
				break;
			case 'LOGIN':
				$a = args( $rest );
				if ( ( $a[0] ?? '' ) === $user && ( $a[1] ?? '' ) === $password ) {
					$authed = true;
					++$state['logins'];
					$w( "$tag OK logged in" );
				} else {
					$w( "$tag NO [AUTHENTICATIONFAILED] Invalid credentials" );
				}
				break;
			case 'AUTHENTICATE':
				[ $mech, $initial ] = explode( ' ', $rest, 2 ) + array( '', '' );
				if ( 'XOAUTH2' !== strtoupper( $mech ) ) {
					$w( "$tag NO unsupported mechanism" );
					break;
				}
				if ( '' === $initial ) {
					$w( '+ ' );
					$initial = rtrim( (string) fgets( $conn ), "\r\n" );
				}
				$sasl  = (string) base64_decode( $initial, true );
				$valid = 1 === preg_match( '/^user=([^\x01]*)\x01auth=Bearer ([^\x01]*)\x01\x01$/', $sasl, $m );
				$state['xoauth2'][] = $valid ? array( 'user' => $m[1], 'token_ok' => $m[2] === $password ) : array( 'malformed' => true );
				if ( $valid && $m[1] === $user && $m[2] === $password ) {
					$authed = true;
					++$state['logins'];
					$w( "$tag OK authenticated" );
					break;
				}
				// Error challenge as Gmail sends it; the client answers with an empty line.
				$w( '+ ' . base64_encode( '{"status":"401","schemes":"Bearer","scope":"https://mail.google.com/"}' ) );
				fgets( $conn );
				$w( "$tag NO [AUTHENTICATIONFAILED] Invalid credentials (Failure)" );
				break;
			case 'SELECT':
				$a = args( $rest );
				if ( ! $authed || 'INBOX' !== strtoupper( $a[0] ?? '' ) ) {
					$w( "$tag NO no such folder" );
					break;
				}
				$msgs = messages( $maildir, $state );
				$w( '* ' . count( $msgs ) . ' EXISTS' );
				$w( '* FLAGS (\\Seen \\Deleted)' );
				$w( "$tag OK [READ-WRITE] selected" );
				break;
			case 'UID SEARCH':
				$uids = array_filter( array_keys( $msgs ), static fn( $u ) => ! in_array( $u, $state['seen'], true ) );
				$w( '* SEARCH' . ( $uids ? ' ' . implode( ' ', $uids ) : '' ) );
				$w( "$tag OK search done" );
				break;
			case 'UID FETCH':
				[ $uid, $what ] = explode( ' ', $rest, 2 ) + array( '', '' );
				$uid            = (int) $uid;
				$seq            = array_search( $uid, array_keys( $msgs ), true );
				if ( isset( $msgs[ $uid ] ) ) {
					if ( stripos( $what, 'RFC822.SIZE' ) !== false ) {
						$w( '* ' . ( $seq + 1 ) . " FETCH (UID $uid RFC822.SIZE " . strlen( $msgs[ $uid ] ) . ')' );
					} else {
						fwrite( $conn, '* ' . ( $seq + 1 ) . " FETCH (UID $uid BODY[] {" . strlen( $msgs[ $uid ] ) . "}\r\n" . $msgs[ $uid ] . ")\r\n" );
					}
				}
				$w( "$tag OK fetch done" );
				break;
			case 'UID STORE':
				[ $uid ] = explode( ' ', $rest, 2 );
				$uid     = (int) $uid;
				if ( stripos( $rest, '\\Seen' ) !== false ) {
					$state['seen'][] = $uid;
				}
				if ( stripos( $rest, '\\Deleted' ) !== false ) {
					$state['deleted'][] = $uid;
				}
				$w( "$tag OK store done" );
				break;
			case 'UID MOVE':
			case 'UID COPY':
				[ $uid, $folder ] = explode( ' ', $rest, 2 ) + array( '', '' );
				$uid              = (int) $uid;
				$folder           = args( $folder )[0] ?? '';
				if ( ( $nomove && 'UID MOVE' === $verb ) || 'Processed' !== $folder ) {
					$w( "$tag NO [TRYCREATE] no such folder" );
					break;
				}
				$state['moved'][ $uid ] = $folder;
				if ( 'UID MOVE' === $verb ) {
					$state['gone'][] = $uid;
					unset( $msgs[ $uid ] );
				}
				$w( "$tag OK done" );
				break;
			case 'EXPUNGE':
			case 'UID EXPUNGE':
				foreach ( array_unique( $state['deleted'] ) as $uid ) {
					$state['gone'][] = $uid;
					unset( $msgs[ $uid ] );
				}
				$state['deleted'] = array();
				$w( "$tag OK expunged" );
				break;
			case 'LOGOUT':
				$w( '* BYE' );
				$w( "$tag OK bye" );
				$save();
				return;
			default:
				$w( "$tag BAD unknown command" );
		}
		$state['seen'] = array_values( array_unique( $state['seen'] ) );
		$state['gone'] = array_values( array_unique( $state['gone'] ) );
		$save();
	}
	$save();
}
