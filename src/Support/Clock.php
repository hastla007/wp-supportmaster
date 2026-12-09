<?php
/**
 * UTC time helper (overridable in tests).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Support;

final class Clock {

	private static ?int $frozen = null;

	public static function timestamp(): int {
		return self::$frozen ?? time();
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s', self::timestamp() );
	}

	public static function at( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/** ISO 8601 (UTC) for API responses. */
	public static function iso( ?string $mysql_gmt ): ?string {
		if ( null === $mysql_gmt || '' === $mysql_gmt ) {
			return null;
		}
		return str_replace( ' ', 'T', $mysql_gmt ) . 'Z';
	}

	/** Localized date and time for display. */
	public static function display( ?string $mysql_gmt ): string {
		if ( null === $mysql_gmt || '' === $mysql_gmt ) {
			return '';
		}
		$ts = (int) strtotime( $mysql_gmt . ' UTC' );
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/** Test helper. */
	public static function freeze( ?int $timestamp ): void {
		self::$frozen = $timestamp;
	}
}
