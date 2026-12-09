<?php
/**
 * Ticket counters of the admin (dashboard cards, menu badge, status filters of the ticket list).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Tickets\TicketRepository;

final class TicketCounts {

	/** Places that count: dashboard cards, menu badge, status filters of the ticket list. */
	public const CONTEXTS = array( 'dashboard', 'menu', 'list' );

	/**
	 * Number of tickets per status for one place, after the filter support_captain_ticket_count_args_v1.
	 *
	 * @param array<string,mixed> $args Same keys as TicketRepository::query() (status is ignored).
	 * @return array<string,int>
	 */
	public static function by_status( TicketRepository $tickets, string $context, array $args = array() ): array {
		return $tickets->count_by_status( self::args( $context, $args ) );
	}

	/**
	 * Arguments of a count after the filter.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	public static function args( string $context, array $args = array() ): array {
		/**
		 * Arguments of a ticket counter in the admin (Pro: key `scope`, so a restricted agent only
		 * counts the tickets they may see).
		 *
		 * @param array<string,mixed> $args    Keys of TicketRepository::query() without `status`.
		 * @param string              $context `dashboard`, `menu` or `list`.
		 * @param int                 $user_id Current user.
		 */
		$filtered = apply_filters( 'support_captain_ticket_count_args_v1', $args, $context, get_current_user_id() );
		return is_array( $filtered ) ? $filtered : $args;
	}
}
