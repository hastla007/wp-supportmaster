<?php
/**
 * Encrypts stored secrets (the IMAP password) with a key derived from the site's AUTH_KEY salt.
 *
 * Format: "sc1:" + base64( nonce | ciphertext ), libsodium secretbox (XSalsa20-Poly1305). A copy of
 * the database alone does not reveal the password; changing the salts makes it unreadable, and the
 * administrator enters it again. Values without the prefix are taken as plain text, so a filter or
 * a constant may provide the password directly.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

final class Secret {

	private const PREFIX = 'sc1:';

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- own storage format.
	}

	/** Plain text; '' when the value cannot be decrypted (salts changed). */
	public static function decrypt( string $stored ): string {
		if ( ! str_starts_with( $stored, self::PREFIX ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- own storage format.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}

	public static function is_encrypted( string $stored ): bool {
		return str_starts_with( $stored, self::PREFIX );
	}

	private static function key(): string {
		return hash_hmac( 'sha256', 'support-captain-mail-secret', wp_salt( 'auth' ), true );
	}
}
