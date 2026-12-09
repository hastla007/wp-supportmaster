<?php
/**
 * Output helpers.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Support;

final class Format {

	/** Message text (stored as plain text) as safe HTML with paragraphs and clickable links. */
	public static function message( string $body ): string {
		return wpautop( make_clickable( esc_html( $body ) ) );
	}
}
