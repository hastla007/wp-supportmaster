<?php
/**
 * Registers the ticket meta table with $wpdb so the WordPress metadata API works for tickets:
 * add_metadata( 'sc_ticket', $ticket_id, $key, $value ). Support Captain Pro stores SLA data,
 * custom fields and similar ticket meta there instead of adding columns.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Database;

use SupportCaptain\Plugin;

final class MetaTable {

	public const META_TYPE = 'sc_ticket';

	public function register( Plugin $plugin ): void {
		self::attach();
		add_action( 'switch_blog', array( self::class, 'attach' ) );
	}

	public static function attach(): void {
		global $wpdb;
		$wpdb->sc_ticketmeta = Tables::name( Tables::META );
	}
}
