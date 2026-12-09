<?php
/**
 * Ticket statuses and priorities.
 *
 * The free core has three statuses (open, in progress, closed) and three priorities. Support
 * Captain Pro adds custom ones through the filters below; every custom status must map to one of
 * the three base states, so lists, counters and the portal keep working without Pro.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

final class TicketStatus {

	public const OPEN        = 'open';
	public const IN_PROGRESS = 'in_progress';
	public const CLOSED      = 'closed';

	public const BASE = array( self::OPEN, self::IN_PROGRESS, self::CLOSED );

	/**
	 * Statuses: key => [label, base]. Keys `^[a-z0-9_]{2,20}$`.
	 *
	 * @return array<string,array{label:string,base:string}>
	 */
	public static function all(): array {
		$core = array(
			self::OPEN        => array(
				'label' => __( 'Open', 'support-captain' ),
				'base'  => self::OPEN,
			),
			self::IN_PROGRESS => array(
				'label' => __( 'In progress', 'support-captain' ),
				'base'  => self::IN_PROGRESS,
			),
			self::CLOSED      => array(
				'label' => __( 'Closed', 'support-captain' ),
				'base'  => self::CLOSED,
			),
		);
		/**
		 * Additional ticket statuses (Pro). Core statuses cannot be removed or changed.
		 *
		 * @param array<string,array{label:string,base:string}> $statuses
		 */
		$extra = apply_filters( 'support_captain_ticket_statuses_v1', $core );
		if ( ! is_array( $extra ) ) {
			return $core;
		}
		foreach ( $extra as $key => $def ) {
			if ( isset( $core[ $key ] ) || ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{2,20}$/', $key ) || ! is_array( $def ) ) {
				continue;
			}
			$base = (string) ( $def['base'] ?? '' );
			if ( ! in_array( $base, self::BASE, true ) ) {
				continue;
			}
			$core[ $key ] = array(
				'label' => sanitize_text_field( (string) ( $def['label'] ?? $key ) ),
				'base'  => $base,
			);
		}
		return $core;
	}

	/** @return array<string,string> key => label */
	public static function labels(): array {
		return array_map( static fn( array $d ): string => $d['label'], self::all() );
	}

	public static function exists( string $status ): bool {
		return isset( self::all()[ $status ] );
	}

	public static function label( string $status ): string {
		return self::all()[ $status ]['label'] ?? $status;
	}

	public static function base( string $status ): string {
		return self::all()[ $status ]['base'] ?? self::OPEN;
	}

	public static function is_closed( string $status ): bool {
		return self::CLOSED === self::base( $status );
	}

	/**
	 * Status keys that belong to a base state (for list filters).
	 *
	 * @return string[]
	 */
	public static function keys_for_base( string $base ): array {
		return array_keys( array_filter( self::all(), static fn( array $d ): bool => $base === $d['base'] ) );
	}

	/**
	 * Priorities: key => label, ordered from low to high.
	 *
	 * @return array<string,string>
	 */
	public static function priorities(): array {
		$core = array(
			'low'    => __( 'Low', 'support-captain' ),
			'normal' => __( 'Normal', 'support-captain' ),
			'high'   => __( 'High', 'support-captain' ),
		);
		/**
		 * Additional priorities (Pro), e.g. `urgent`. Core priorities stay.
		 *
		 * @param array<string,string> $priorities
		 */
		$extra = apply_filters( 'support_captain_ticket_priorities_v1', $core );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $key => $label ) {
				if ( is_string( $key ) && ! isset( $core[ $key ] ) && preg_match( '/^[a-z0-9_]{2,20}$/', $key ) ) {
					$core[ $key ] = sanitize_text_field( (string) $label );
				}
			}
		}
		return $core;
	}

	public static function priority_label( string $priority ): string {
		return self::priorities()[ $priority ] ?? $priority;
	}
}
