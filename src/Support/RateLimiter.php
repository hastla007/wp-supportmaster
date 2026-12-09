<?php
/**
 * Simple fixed-window rate limit per visitor (hashed IP, no address is stored).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Support;

final class RateLimiter {

	/** True when the visitor may act once more; counts the attempt. */
	public static function hit( string $bucket, int $limit, int $window = HOUR_IN_SECONDS ): bool {
		$key   = 'support_captain_rl_' . substr( hash( 'sha256', $bucket . '|' . self::client() . '|' . wp_salt( 'nonce' ) ), 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}

	private static function client(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * Client address for rate limits (e.g. behind a trusted proxy).
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		return (string) apply_filters( 'support_captain_client_ip_v1', $ip );
	}
}
