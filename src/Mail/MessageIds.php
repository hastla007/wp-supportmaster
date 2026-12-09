<?php
/**
 * Message-IDs of outgoing ticket mails, so replies can be matched through In-Reply-To and
 * References even when the subject was changed.
 *
 * Format: `sc.<ticket>.<token>[.<random>]@<host>`; the token is an HMAC of the ticket ID with the
 * site's auth salt. Only this site can produce valid IDs, so a matching header proves that the
 * sender answered a mail of this ticket (used to accept agent replies by e-mail).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

final class MessageIds {

	/** Thread root of a ticket (In-Reply-To/References of every mail of the ticket). */
	public static function root( int $ticket_id ): string {
		return 'sc.' . $ticket_id . '.' . self::token( $ticket_id ) . '@' . self::host();
	}

	/** A new unique Message-ID for one mail of the ticket. */
	public static function create( int $ticket_id ): string {
		return 'sc.' . $ticket_id . '.' . self::token( $ticket_id ) . '.' . bin2hex( random_bytes( 6 ) ) . '@' . self::host();
	}

	/** Ticket ID of one of our Message-IDs (without angle brackets); 0 if foreign or forged. */
	public static function ticket_id( string $message_id ): int {
		if ( ! preg_match( '/^sc\.(\d{1,19})\.([a-f0-9]{16})(\.[a-f0-9]+)?@/i', trim( $message_id, '<> ' ), $m ) ) {
			return 0;
		}
		$id = (int) $m[1];
		return $id > 0 && hash_equals( self::token( $id ), strtolower( $m[2] ) ) ? $id : 0;
	}

	private static function token( int $ticket_id ): string {
		return substr( hash_hmac( 'sha256', 'mail-thread|' . $ticket_id, wp_salt( 'auth' ) ), 0, 16 );
	}

	private static function host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) && '' !== $host ? strtolower( $host ) : 'localhost';
		return (string) preg_replace( '/[^a-z0-9.-]/', '', $host );
	}
}
