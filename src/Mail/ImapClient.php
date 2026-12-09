<?php
/**
 * Lean IMAP4rev1 client over stream_socket_client() (RFC 3501, MOVE RFC 6851, UIDPLUS RFC 4315).
 *
 * Covers exactly what the inbox needs: LOGIN or AUTHENTICATE XOAUTH2 (OAuth 2.0 access token for
 * Gmail and Microsoft 365, config `auth` = `xoauth2`, the token in `password`), SELECT, UID SEARCH UNSEEN, UID FETCH BODY.PEEK[],
 * UID STORE, UID MOVE (or COPY + EXPUNGE), LOGOUT. Needs no ext-imap, which is no longer bundled
 * with PHP 8.4+. Encryption: implicit TLS ("ssl", port 993), STARTTLS ("tls", port 143) or none.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

// phpcs:disable WordPress.WP.AlternativeFunctions -- network socket, not the file system.

final class ImapClient implements MailboxTransport {

	/** Largest literal we accept from the server (bytes). */
	private const MAX_LITERAL = 64 * 1024 * 1024;

	/** @var resource|null */
	private $stream = null;

	private int $tag = 0;

	/** @var string[] */
	private array $caps = array();

	/**
	 * @param array{host:string,port:int,encryption:string,user:string,password:string,auth?:string,folder?:string,verify_peer?:bool,timeout?:int} $config
	 *        `auth`: `login` (default) or `xoauth2` (`password` holds the OAuth 2.0 access token).
	 */
	public function __construct( private array $config ) {}

	public function open(): true|\WP_Error {
		$host       = (string) $this->config['host'];
		$port       = (int) $this->config['port'];
		$encryption = (string) $this->config['encryption'];
		$timeout    = (int) ( $this->config['timeout'] ?? 20 );
		if ( '' === $host || $port < 1 ) {
			return new \WP_Error( 'mail_config', __( 'Please enter the IMAP server and port.', 'support-captain' ) );
		}
		$verify  = (bool) ( $this->config['verify_peer'] ?? true );
		$context = stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'       => $verify,
					'verify_peer_name'  => $verify,
					'allow_self_signed' => ! $verify,
					'peer_name'         => $host,
					'SNI_enabled'       => true,
				),
			)
		);
		$scheme  = 'ssl' === $encryption ? 'ssl' : 'tcp';
		$errno   = 0;
		$errstr  = '';
		$stream  = @stream_socket_client( "$scheme://$host:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported as WP_Error.
		if ( ! is_resource( $stream ) ) {
			/* translators: 1: host:port, 2: error message */
			return new \WP_Error( 'mail_connect', sprintf( __( 'Could not connect to %1$s: %2$s', 'support-captain' ), "$host:$port", '' !== $errstr ? $errstr : __( 'connection failed', 'support-captain' ) ) );
		}
		stream_set_timeout( $stream, max( 5, $timeout ) );
		$this->stream = $stream;

		$greeting = $this->read_line();
		if ( is_wp_error( $greeting ) || ! preg_match( '/^\* (OK|PREAUTH)/i', $greeting ) ) {
			$this->close_stream();
			return new \WP_Error( 'mail_connect', __( 'The server did not answer like an IMAP server.', 'support-captain' ) );
		}

		if ( 'tls' === $encryption ) {
			$res = $this->command( 'STARTTLS' );
			if ( is_wp_error( $res ) || 'OK' !== $res['status'] ) {
				$this->close_stream();
				return new \WP_Error( 'mail_tls', __( 'The server does not support STARTTLS. Try SSL/TLS on port 993.', 'support-captain' ) );
			}
			$crypto = @stream_socket_enable_crypto( $stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reported as WP_Error.
			if ( true !== $crypto ) {
				$this->close_stream();
				return new \WP_Error( 'mail_tls', __( 'The encrypted connection could not be established (certificate?).', 'support-captain' ) );
			}
		}

		$res = 'xoauth2' === ( $this->config['auth'] ?? 'login' )
			? $this->authenticate_xoauth2( (string) $this->config['user'], (string) $this->config['password'] )
			: $this->command( 'LOGIN', array( (string) $this->config['user'], (string) $this->config['password'] ) );
		if ( is_wp_error( $res ) ) {
			$this->close_stream();
			return $res;
		}
		if ( 'OK' !== $res['status'] ) {
			$this->close_stream();
			/* translators: %s: server message */
			return new \WP_Error( 'mail_login', sprintf( __( 'Login failed: %s', 'support-captain' ), self::safe_text( $res['text'] ) ) );
		}

		$caps = $this->command( 'CAPABILITY' );
		if ( ! is_wp_error( $caps ) ) {
			foreach ( $caps['untagged'] as $line ) {
				if ( preg_match( '/^\* CAPABILITY (.*)$/i', $line['line'], $m ) ) {
					$this->caps = array_map( 'strtoupper', preg_split( '/\s+/', trim( $m[1] ) ) ?: array() );
				}
			}
		}

		$folder = (string) ( $this->config['folder'] ?? 'INBOX' );
		$res    = $this->command( 'SELECT', array( self::folder_name( '' !== $folder ? $folder : 'INBOX' ) ), true );
		if ( is_wp_error( $res ) ) {
			$this->close_stream();
			return $res;
		}
		if ( 'OK' !== $res['status'] ) {
			$this->close_stream();
			/* translators: 1: folder, 2: server message */
			return new \WP_Error( 'mail_folder', sprintf( __( 'The folder %1$s could not be opened: %2$s', 'support-captain' ), $folder, self::safe_text( $res['text'] ) ) );
		}
		return true;
	}

	/** UIDs of unread messages in the open folder, oldest first. */
	public function unseen( int $limit ): array|\WP_Error {
		$res = $this->command( 'UID SEARCH UNSEEN' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'OK' !== $res['status'] ) {
			return new \WP_Error( 'mail_protocol', self::safe_text( $res['text'] ) );
		}
		$uids = array();
		foreach ( $res['untagged'] as $line ) {
			if ( preg_match( '/^\* SEARCH\s*(.*)$/i', $line['line'], $m ) ) {
				foreach ( preg_split( '/\s+/', trim( $m[1] ) ) ?: array() as $uid ) {
					if ( ctype_digit( $uid ) ) {
						$uids[] = (int) $uid;
					}
				}
			}
		}
		sort( $uids );
		return array_slice( array_values( array_unique( $uids ) ), 0, max( 1, $limit ) );
	}

	public function size( int $uid ): int {
		$res = $this->command( 'UID FETCH ' . $uid . ' (RFC822.SIZE)' );
		if ( is_wp_error( $res ) ) {
			return 0;
		}
		foreach ( $res['untagged'] as $line ) {
			if ( preg_match( '/RFC822\.SIZE (\d+)/i', $line['line'], $m ) ) {
				return (int) $m[1];
			}
		}
		return 0;
	}

	public function fetch( int $uid ): string|\WP_Error {
		$res = $this->command( 'UID FETCH ' . $uid . ' (BODY.PEEK[])' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		foreach ( $res['untagged'] as $line ) {
			if ( preg_match( '/^\* \d+ FETCH /i', $line['line'] ) && isset( $line['literals'][0] ) ) {
				return $line['literals'][0];
			}
		}
		/* translators: %d: message ID */
		return new \WP_Error( 'mail_protocol', sprintf( __( 'Message %d could not be read.', 'support-captain' ), $uid ) );
	}

	public function mark_seen( int $uid ): true|\WP_Error {
		$res = $this->command( 'UID STORE ' . $uid . ' +FLAGS.SILENT (\\Seen)' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return 'OK' === $res['status'] ? true : new \WP_Error( 'mail_protocol', self::safe_text( $res['text'] ) );
	}

	public function move( int $uid, string $folder ): true|\WP_Error {
		$target = self::folder_name( $folder );
		if ( in_array( 'MOVE', $this->caps, true ) ) {
			$res = $this->command( 'UID MOVE ' . $uid, array( $target ), true );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			return 'OK' === $res['status'] ? true : self::move_error( $folder, $res['text'] );
		}
		$res = $this->command( 'UID COPY ' . $uid, array( $target ), true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'OK' !== $res['status'] ) {
			return self::move_error( $folder, $res['text'] );
		}
		$res = $this->command( 'UID STORE ' . $uid . ' +FLAGS.SILENT (\\Seen \\Deleted)' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Without UIDPLUS a plain EXPUNGE also removes other messages flagged \Deleted by someone else.
		$res = $this->command( in_array( 'UIDPLUS', $this->caps, true ) ? 'UID EXPUNGE ' . $uid : 'EXPUNGE' );
		return is_wp_error( $res ) ? $res : true;
	}

	public function close(): void {
		if ( is_resource( $this->stream ) ) {
			$this->command( 'LOGOUT' );
		}
		$this->close_stream();
	}

	/** @return string[] Capabilities reported after login. */
	public function capabilities(): array {
		return $this->caps;
	}

	/**
	 * SASL XOAUTH2 initial response (Google and Microsoft): base64 of
	 * "user=<user>^Aauth=Bearer <token>^A^A".
	 */
	public static function xoauth2( string $user, string $token ): string {
		return base64_encode( 'user=' . $user . "\x01auth=Bearer " . $token . "\x01\x01" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SASL encoding.
	}

	// ---------------------------------------------------------------------
	// Protocol
	// ---------------------------------------------------------------------

	/**
	 * AUTHENTICATE XOAUTH2 with the initial response in the command (RFC 4959). A server without
	 * SASL-IR asks with an empty "+": the response follows then. On a wrong token the server sends
	 * an error challenge ("+ <base64 JSON>"), which is answered with an empty line; the tagged NO
	 * follows.
	 *
	 * @return array{status:string,text:string,untagged:array<int,array{line:string,literals:string[]}>}|\WP_Error
	 */
	private function authenticate_xoauth2( string $user, string $token ): array|\WP_Error {
		if ( '' === $token ) {
			return array(
				'status'   => 'NO',
				'text'     => __( 'no access token', 'support-captain' ),
				'untagged' => array(),
			);
		}
		$tag      = 'SC' . ( ++$this->tag );
		$response = self::xoauth2( $user, $token );
		$sent     = $this->write( $tag . ' AUTHENTICATE XOAUTH2 ' . $response . "\r\n" );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		$untagged = array();
		$answered = false;
		while ( true ) {
			$line = $this->read_line();
			if ( is_wp_error( $line ) ) {
				return $line;
			}
			if ( str_starts_with( $line, '+' ) ) {
				// Empty challenge without SASL-IR: send the response once; otherwise an error challenge.
				$reply    = ( ! $answered && '' === trim( substr( $line, 1 ) ) ) ? $response : '';
				$answered = true;
				$sent     = $this->write( $reply . "\r\n" );
				if ( is_wp_error( $sent ) ) {
					return $sent;
				}
				continue;
			}
			if ( str_starts_with( $line, $tag . ' ' ) ) {
				$rest = substr( $line, strlen( $tag ) + 1 );
				$sp   = strpos( $rest, ' ' );
				return array(
					'status'   => strtoupper( false === $sp ? $rest : substr( $rest, 0, $sp ) ),
					'text'     => false === $sp ? '' : substr( $rest, $sp + 1 ),
					'untagged' => $untagged,
				);
			}
			$untagged[] = array(
				'line'     => $line,
				'literals' => array(),
			);
		}
	}

	/**
	 * Sends a command and reads until its tagged answer.
	 *
	 * @param string[] $args      Arguments, sent as quoted strings or literals.
	 * @param bool     $preencoded Arguments are already IMAP atoms/quoted (folder names).
	 * @return array{status:string,text:string,untagged:array<int,array{line:string,literals:string[]}>}|\WP_Error
	 */
	private function command( string $command, array $args = array(), bool $preencoded = false ): array|\WP_Error {
		if ( ! is_resource( $this->stream ) ) {
			return new \WP_Error( 'mail_connect', __( 'The connection to the mail server was lost.', 'support-captain' ) );
		}
		$tag  = 'SC' . ( ++$this->tag );
		$line = $tag . ' ' . $command;
		foreach ( $args as $arg ) {
			if ( $preencoded || self::is_quotable( $arg ) ) {
				$line .= ' ' . ( $preencoded ? $arg : self::quote( $arg ) );
				continue;
			}
			// Literal: announce, wait for the continuation, then send the bytes.
			$sent = $this->write( $line . ' {' . strlen( $arg ) . "}\r\n" );
			if ( is_wp_error( $sent ) ) {
				return $sent;
			}
			$cont = $this->read_line();
			if ( is_wp_error( $cont ) ) {
				return $cont;
			}
			if ( ! str_starts_with( $cont, '+' ) ) {
				return array(
					'status'   => 'BAD',
					'text'     => $cont,
					'untagged' => array(),
				);
			}
			$line = $arg;
		}
		$sent = $this->write( $line . "\r\n" );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		$untagged = array();
		while ( true ) {
			$resp = $this->read_response();
			if ( is_wp_error( $resp ) ) {
				return $resp;
			}
			if ( str_starts_with( $resp['line'], $tag . ' ' ) ) {
				$rest = substr( $resp['line'], strlen( $tag ) + 1 );
				$sp   = strpos( $rest, ' ' );
				return array(
					'status'   => strtoupper( false === $sp ? $rest : substr( $rest, 0, $sp ) ),
					'text'     => false === $sp ? '' : substr( $rest, $sp + 1 ),
					'untagged' => $untagged,
				);
			}
			$untagged[] = $resp;
		}
	}

	/**
	 * One response line with its literals ("{n}" followed by n bytes, possibly several).
	 *
	 * @return array{line:string,literals:string[]}|\WP_Error
	 */
	private function read_response(): array|\WP_Error {
		$line     = '';
		$literals = array();
		while ( true ) {
			$part = $this->read_line();
			if ( is_wp_error( $part ) ) {
				return $part;
			}
			if ( preg_match( '/\{(\d+)\}$/', $part, $m ) ) {
				$len = (int) $m[1];
				if ( $len > self::MAX_LITERAL ) {
					return new \WP_Error( 'mail_protocol', __( 'The message is too large.', 'support-captain' ) );
				}
				$data = $this->read_bytes( $len );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				$literals[] = $data;
				$line      .= substr( $part, 0, -strlen( $m[0] ) ) . '{' . ( count( $literals ) - 1 ) . '}';
				continue;
			}
			$line .= $part;
			return array(
				'line'     => $line,
				'literals' => $literals,
			);
		}
	}

	/** One line without CRLF. */
	private function read_line(): string|\WP_Error {
		$line = fgets( $this->stream, 1024 * 1024 );
		if ( false === $line ) {
			$meta = stream_get_meta_data( $this->stream );
			return new \WP_Error( 'mail_connect', ! empty( $meta['timed_out'] ) ? __( 'The mail server did not answer in time.', 'support-captain' ) : __( 'The connection to the mail server was lost.', 'support-captain' ) );
		}
		return rtrim( $line, "\r\n" );
	}

	private function read_bytes( int $len ): string|\WP_Error {
		$data = '';
		$have = 0;
		while ( $have < $len ) {
			$chunk = fread( $this->stream, min( 65536, $len - $have ) );
			if ( false === $chunk || ( '' === $chunk && feof( $this->stream ) ) ) {
				return new \WP_Error( 'mail_connect', __( 'The connection to the mail server was lost.', 'support-captain' ) );
			}
			if ( '' === $chunk ) {
				$meta = stream_get_meta_data( $this->stream );
				if ( ! empty( $meta['timed_out'] ) ) {
					return new \WP_Error( 'mail_connect', __( 'The mail server did not answer in time.', 'support-captain' ) );
				}
			}
			$data .= $chunk;
			$have += strlen( $chunk );
		}
		return $data;
	}

	private function write( string $data ): true|\WP_Error {
		$total = strlen( $data );
		$done  = 0;
		while ( $done < $total ) {
			$n = fwrite( $this->stream, substr( $data, $done ) );
			if ( false === $n || 0 === $n ) {
				return new \WP_Error( 'mail_connect', __( 'The connection to the mail server was lost.', 'support-captain' ) );
			}
			$done += $n;
		}
		return true;
	}

	private function close_stream(): void {
		if ( is_resource( $this->stream ) ) {
			fclose( $this->stream );
		}
		$this->stream = null;
	}

	private static function is_quotable( string $value ): bool {
		return ! preg_match( '/[\x00\r\n\x80-\xff]/', $value ) && strlen( $value ) < 1000;
	}

	public static function quote( string $value ): string {
		return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value ) . '"';
	}

	/** Folder name in modified UTF-7 (RFC 3501, 5.1.3), quoted. */
	public static function folder_name( string $folder ): string {
		$folder = trim( $folder );
		if ( preg_match( '/[^\x20-\x7e]/', $folder ) ) {
			$folder = (string) mb_convert_encoding( $folder, 'UTF7-IMAP', 'UTF-8' );
		}
		return self::quote( $folder );
	}

	private static function move_error( string $folder, string $text ): \WP_Error {
		/* translators: 1: folder, 2: server message */
		return new \WP_Error( 'mail_folder', sprintf( __( 'The message could not be moved to %1$s: %2$s', 'support-captain' ), $folder, self::safe_text( $text ) ) );
	}

	/** Server text for messages: printable, short. */
	private static function safe_text( string $text ): string {
		$text = trim( (string) preg_replace( '/[^\x20-\x7e]/', '', $text ) );
		return '' !== $text ? mb_substr( $text, 0, 200 ) : __( 'no details', 'support-captain' );
	}
}
