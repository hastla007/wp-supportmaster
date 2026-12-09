<?php
/**
 * Ticket events without personal data, for the Captain Suite (suite events `support.*`).
 *
 * The ticket actions of the public contract (`support_captain_ticket_created_v1` and friends) hand
 * over the full DTOs with subject, text, name, e-mail address and the magic link. This module
 * repeats each of them as an event action whose only argument is a small payload
 * `support_captain.event.v1` built from a fixed list of allowed fields (positive list): IDs,
 * status, priority, source, counters and times. Never a subject, message text, name, e-mail
 * address, access key, link, file name or IP address.
 *
 * The event actions fire always, after the write (autocommit), whoever listens. Support Captain
 * does not ask whether a consumer or an add-on exists and does not know one; an adapter in an
 * add-on turns the payloads into suite events.
 *
 * Imports (Import\TicketImporter) write directly into the tables and fire none of the ticket
 * actions, so they fire no event either. A privacy erasure fires no event.
 *
 * Event actions (all since 1.0.0, one argument `array $payload`):
 *
 * - `support_captain_event_ticket_created_v1`        ticket created (portal, admin, REST, mail, Form Captain, API)
 * - `support_captain_event_ticket_replied_v1`        message added (customer, agent, system; internal notes flagged)
 * - `support_captain_event_ticket_status_changed_v1` every status change
 * - `support_captain_event_ticket_closed_v1`         status change into the base state `closed`
 * - `support_captain_event_ticket_reopened_v1`       status change out of the base state `closed`
 * - `support_captain_event_ticket_deleted_v1`        ticket deleted
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Integrations;

use SupportCaptain\Plugin;
use SupportCaptain\Support\Clock;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class SuiteEvents {

	/** Payload schema of every event action. */
	public const SCHEMA = 'support_captain.event.v1';

	public const CREATED        = 'support_captain_event_ticket_created_v1';
	public const REPLIED        = 'support_captain_event_ticket_replied_v1';
	public const STATUS_CHANGED = 'support_captain_event_ticket_status_changed_v1';
	public const CLOSED         = 'support_captain_event_ticket_closed_v1';
	public const REOPENED       = 'support_captain_event_ticket_reopened_v1';
	public const DELETED        = 'support_captain_event_ticket_deleted_v1';

	/** Priority on the ticket actions: before the usual callbacks at 10, so a failing callback there cannot stop the event. */
	private const PRIORITY = 5;

	public function __construct( private TicketService $service ) {}

	public function register( Plugin $plugin ): void {
		add_action( 'support_captain_ticket_created_v1', array( $this, 'on_created' ), self::PRIORITY, 1 );
		add_action( 'support_captain_reply_added_v1', array( $this, 'on_reply' ), self::PRIORITY, 2 );
		add_action( 'support_captain_ticket_status_changed_v1', array( $this, 'on_status' ), self::PRIORITY, 4 );
		add_action( 'support_captain_ticket_deleted_v1', array( $this, 'on_deleted' ), self::PRIORITY, 1 );
	}

	/**
	 * @param mixed $ticket Ticket DTO.
	 */
	public function on_created( $ticket ): void {
		if ( ! is_array( $ticket ) || empty( $ticket['id'] ) ) {
			return;
		}
		$user = get_current_user_id();
		$this->fire(
			self::CREATED,
			'created',
			(int) $ticket['id'],
			(string) ( $ticket['created_gmt'] ?? '' ),
			$user > 0 ? $user : null,
			self::ticket_fields( $ticket, true )
		);
	}

	/**
	 * @param mixed $message Message DTO.
	 * @param mixed $ticket  Ticket DTO after the change.
	 */
	public function on_reply( $message, $ticket ): void {
		if ( ! is_array( $message ) || ! is_array( $ticket ) || empty( $ticket['id'] ) || empty( $message['id'] ) ) {
			return;
		}
		$author_type = (string) ( $message['author_type'] ?? '' );
		$author_id   = isset( $message['author_id'] ) ? (int) $message['author_id'] : 0;
		$fields      = self::ticket_fields( $ticket, false );
		$fields     += array(
			'message_id'       => (int) $message['id'],
			'author_type'      => in_array( $author_type, array( 'customer', 'agent', 'system' ), true ) ? $author_type : 'system',
			'is_internal'      => ! empty( $message['is_internal'] ),
			'attachment_count' => is_array( $message['attachments'] ?? null ) ? count( $message['attachments'] ) : 0,
		);
		$this->fire( self::REPLIED, 'replied', (int) $ticket['id'], (string) ( $message['created_gmt'] ?? '' ), $author_id > 0 ? $author_id : null, $fields );
	}

	/**
	 * One status change gives `status_changed` and, when the base state crosses `closed`, also
	 * `closed` or `reopened`.
	 *
	 * @param mixed $ticket_id Ticket ID.
	 * @param mixed $old       Previous status.
	 * @param mixed $new       New status.
	 * @param mixed $actor_id  User who changed it, null for the system or a guest.
	 */
	public function on_status( $ticket_id, $old, $new, $actor_id = null ): void {
		$ticket_id = (int) $ticket_id;
		$ticket    = $ticket_id > 0 ? $this->service->get( $ticket_id ) : null;
		if ( null === $ticket ) {
			return;
		}
		$old    = self::status_key( (string) $old );
		$new    = self::status_key( (string) $new );
		$actor  = null !== $actor_id && (int) $actor_id > 0 ? (int) $actor_id : null;
		$now    = (string) Clock::iso( Clock::now() );
		$fields = self::ticket_fields( $ticket, false );

		$fields['status']               = $new;
		$fields['status_base']          = TicketStatus::base( $new );
		$fields['previous_status']      = $old;
		$fields['previous_status_base'] = TicketStatus::base( $old );

		$this->fire( self::STATUS_CHANGED, 'status_changed', $ticket_id, $now, $actor, $fields );
		$was_closed = TicketStatus::CLOSED === $fields['previous_status_base'];
		$is_closed  = TicketStatus::CLOSED === $fields['status_base'];
		if ( ! $was_closed && $is_closed ) {
			$this->fire( self::CLOSED, 'closed', $ticket_id, $now, $actor, $fields );
		} elseif ( $was_closed && ! $is_closed ) {
			$this->fire( self::REOPENED, 'reopened', $ticket_id, $now, $actor, $fields );
		}
	}

	/**
	 * @param mixed $ticket_id Ticket ID (the row is gone).
	 */
	public function on_deleted( $ticket_id ): void {
		$ticket_id = (int) $ticket_id;
		if ( $ticket_id < 1 ) {
			return;
		}
		$user = get_current_user_id();
		$this->fire( self::DELETED, 'deleted', $ticket_id, (string) Clock::iso( Clock::now() ), $user > 0 ? $user : null, array() );
	}

	/**
	 * Allowed fields of a ticket DTO (positive list). Everything else of the DTO stays in this call.
	 *
	 * @param array<string,mixed> $ticket   Ticket DTO.
	 * @param bool                $creation Also the fields that only matter on creation (source, form).
	 * @return array<string,mixed>
	 */
	private static function ticket_fields( array $ticket, bool $creation ): array {
		$status   = self::status_key( (string) ( $ticket['status'] ?? '' ) );
		$customer = isset( $ticket['customer_user_id'] ) ? (int) $ticket['customer_user_id'] : 0;
		$assignee = isset( $ticket['assignee_id'] ) ? (int) $ticket['assignee_id'] : 0;
		$fields   = array(
			'status'           => $status,
			'status_base'      => TicketStatus::base( $status ),
			'priority'         => self::key( (string) ( $ticket['priority'] ?? '' ) ),
			'department'       => self::key( (string) ( $ticket['department'] ?? '' ) ),
			'has_account'      => $customer > 0,
			'customer_user_id' => $customer > 0 ? $customer : null,
			'assignee_user_id' => $assignee > 0 ? $assignee : null,
		);
		if ( $creation ) {
			$form_id           = isset( $ticket['form_id'] ) ? (int) $ticket['form_id'] : 0;
			$fields['source']  = self::key( (string) ( $ticket['source'] ?? '' ) );
			$fields['form_id'] = $form_id > 0 ? $form_id : null;
		}
		return $fields;
	}

	/** A status key as the core stores it (`^[a-z0-9_]{2,20}$`), else `other`. */
	private static function status_key( string $status ): string {
		return 1 === preg_match( '/^[a-z0-9_]{2,20}$/', $status ) ? $status : 'other';
	}

	/**
	 * A machine key (`^[a-z0-9_-]{1,40}$`), else null. Keeps free text such as a department typed
	 * as a label out of the payload.
	 */
	private static function key( string $value ): ?string {
		return 1 === preg_match( '/^[a-z0-9_-]{1,40}$/', $value ) ? $value : null;
	}

	/**
	 * @param array<string,mixed> $fields Allowed fields only.
	 */
	private function fire( string $hook, string $event, int $ticket_id, string $occurred_at, ?int $actor, array $fields ): void {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $occurred_at ) ) {
			$occurred_at = (string) Clock::iso( Clock::now() );
		}
		$payload = array(
			'schema'        => self::SCHEMA,
			'event'         => $event,
			'ticket_id'     => $ticket_id,
			'occurred_at'   => $occurred_at,
			'actor_user_id' => $actor,
		) + $fields;

		/**
		 * A ticket event without personal data (payload `support_captain.event.v1`, docs/spec/api-v1.md).
		 *
		 * @param array<string,mixed> $payload
		 */
		do_action( $hook, $payload ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $hook is one of the prefixed constants of this class.
	}
}
