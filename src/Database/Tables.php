<?php
/**
 * Table name registry.
 *
 * Own tables keep tickets out of wp_posts (fast filters by status, customer and agent).
 * Prefix `sc_` like `fc_` in Form Captain: every Captain plugin owns its tables.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Database;

final class Tables {

	public const TICKETS  = 'sc_tickets';
	public const MESSAGES = 'sc_ticket_messages';
	/** WordPress metadata table for the meta type `sc_ticket` (add_metadata( 'sc_ticket', … )). */
	public const META        = 'sc_ticketmeta';
	public const ATTACHMENTS = 'sc_ticket_attachments';

	public const ALL = array(
		self::TICKETS,
		self::MESSAGES,
		self::META,
		self::ATTACHMENTS,
	);

	public static function name( string $table ): string {
		global $wpdb;
		return $wpdb->prefix . $table;
	}
}
