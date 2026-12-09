<?php
/**
 * Ticket use cases: create, reply, change status and priority, delete, access checks.
 *
 * All entry points (portal, admin, REST, Form Captain, public PHP API) go through this service, so
 * validation, events and mails behave the same everywhere. Handlers contain no business logic.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Database\MetaTable;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Clock;

final class TicketService {

	public const MAX_SUBJECT = 190;
	public const MAX_BODY    = 20000;

	/** Known sources; add-ons may use their own `^[a-z0-9_]{2,20}$`. */
	public const SOURCES = array( 'portal', 'admin', 'form_captain', 'api', 'email' );

	public function __construct(
		private TicketRepository $tickets,
		private MessageRepository $messages,
		private Attachments $attachments
	) {}

	/**
	 * Creates a ticket with its first message.
	 *
	 * Input keys: subject, message, email, name, user_id, priority, department, source, source_ref
	 * (idempotency: the same ref returns the existing ticket), form_id, entry_id, files (see
	 * Attachments::normalize(); PHP callers may pass `path` and `name` for local files), meta
	 * (key => scalar, stored as ticket meta; keys `^[a-z0-9_]{1,64}$`).
	 *
	 * @param array<string,mixed> $input
	 * @return array{ticket:array<string,mixed>,access_key:?string,created:bool}|\WP_Error
	 */
	public function create( array $input ): array|\WP_Error {
		$source_ref = isset( $input['source_ref'] ) ? substr( sanitize_text_field( (string) $input['source_ref'] ), 0, 190 ) : '';
		if ( '' !== $source_ref ) {
			$existing = $this->tickets->find_by_source_ref( $source_ref );
			if ( $existing ) {
				return array(
					'ticket'     => $this->dto( $existing ),
					'access_key' => null,
					'created'    => false,
				);
			}
		}

		$user_id = isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0;
		$user    = $user_id ? get_userdata( $user_id ) : false;
		$email   = sanitize_email( (string) ( $input['email'] ?? '' ) );
		if ( '' === $email && $user ) {
			$email = (string) $user->user_email;
		}
		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		if ( '' === $name && $user ) {
			$name = (string) $user->display_name;
		}
		$subject = $this->clean_subject( (string) ( $input['subject'] ?? '' ) );
		$body    = $this->clean_body( (string) ( $input['message'] ?? '' ) );

		$errors = new \WP_Error();
		if ( ! is_email( $email ) ) {
			$errors->add( 'invalid_email', __( 'Please enter a valid e-mail address.', 'support-captain' ) );
		}
		if ( '' === $subject ) {
			$errors->add( 'missing_subject', __( 'Please enter a subject.', 'support-captain' ) );
		}
		if ( '' === $body ) {
			$errors->add( 'missing_message', __( 'Please describe your request.', 'support-captain' ) );
		}
		$files = $this->attachments->validate( is_array( $input['files'] ?? null ) ? $input['files'] : array(), ! $user );
		if ( is_wp_error( $files ) ) {
			$errors->merge_from( $files );
		}
		if ( $errors->has_errors() ) {
			return $errors;
		}

		$priority = sanitize_key( (string) ( $input['priority'] ?? '' ) );
		if ( ! array_key_exists( $priority, TicketStatus::priorities() ) ) {
			$priority = Settings::string( 'default_priority' );
		}
		$source = sanitize_key( (string) ( $input['source'] ?? 'portal' ) );
		if ( ! preg_match( '/^[a-z0-9_]{2,20}$/', $source ) ) {
			$source = 'api';
		}

		$now  = Clock::now();
		$data = array(
			'subject'          => $subject,
			'status'           => TicketStatus::OPEN,
			'priority'         => $priority,
			'department'       => isset( $input['department'] ) ? substr( sanitize_text_field( (string) $input['department'] ), 0, 60 ) : null,
			'customer_user_id' => $user ? (int) $user->ID : null,
			'customer_email'   => $email,
			'customer_name'    => substr( $name, 0, 190 ),
			'assignee_id'      => null,
			'access_nonce'     => self::new_nonce(),
			'source'           => $source,
			'source_ref'       => '' !== $source_ref ? $source_ref : null,
			'form_id'          => isset( $input['form_id'] ) ? absint( $input['form_id'] ) : null,
			'entry_id'         => isset( $input['entry_id'] ) ? absint( $input['entry_id'] ) : null,
			'last_reply_by'    => 'customer',
			'created_gmt'      => $now,
			'updated_gmt'      => $now,
			'last_reply_gmt'   => $now,
		);

		/**
		 * Changes a new ticket before it is saved: routing of Support Captain Pro (priority,
		 * department, assignee). Only these keys are taken over.
		 *
		 * @param array{priority:string,department:?string,assignee_id:?int,status:string} $routing
		 * @param array<string,mixed>                                                    $input Raw input of the caller.
		 */
		$routing = apply_filters(
			'support_captain_ticket_routing_v1',
			array(
				'priority'    => $data['priority'],
				'department'  => $data['department'],
				'assignee_id' => null,
				'status'      => $data['status'],
			),
			$input
		);
		if ( is_array( $routing ) ) {
			if ( isset( $routing['priority'] ) && array_key_exists( (string) $routing['priority'], TicketStatus::priorities() ) ) {
				$data['priority'] = (string) $routing['priority'];
			}
			if ( array_key_exists( 'department', $routing ) ) {
				$data['department'] = null === $routing['department'] ? null : substr( sanitize_text_field( (string) $routing['department'] ), 0, 60 );
			}
			if ( ! empty( $routing['assignee_id'] ) && user_can( (int) $routing['assignee_id'], Capabilities::HANDLE_TICKETS ) ) {
				$data['assignee_id'] = (int) $routing['assignee_id'];
			}
			if ( isset( $routing['status'] ) && TicketStatus::exists( (string) $routing['status'] ) && ! TicketStatus::is_closed( (string) $routing['status'] ) ) {
				$data['status'] = (string) $routing['status'];
			}
		}

		$id = $this->tickets->insert( $data );
		if ( ! $id ) {
			// A parallel request with the same source_ref won the unique key.
			if ( '' !== $source_ref ) {
				$existing = $this->tickets->find_by_source_ref( $source_ref );
				if ( $existing ) {
					return array(
						'ticket'     => $this->dto( $existing ),
						'access_key' => null,
						'created'    => false,
					);
				}
			}
			return new \WP_Error( 'storage_failed', __( 'The ticket could not be saved. Please try again.', 'support-captain' ) );
		}
		$message_id = $this->messages->insert(
			array(
				'ticket_id'   => $id,
				'author_type' => 'customer',
				'author_id'   => $user ? (int) $user->ID : null,
				'author_name' => $data['customer_name'],
				'body'        => $body,
				'created_gmt' => $now,
			)
		);
		if ( $message_id && is_array( $files ) ) {
			$this->attachments->store( $id, $message_id, $files );
		}
		foreach ( is_array( $input['meta'] ?? null ) ? $input['meta'] : array() as $meta_key => $meta_value ) {
			if ( is_string( $meta_key ) && preg_match( '/^[a-z0-9_]{1,64}$/', $meta_key ) && is_scalar( $meta_value ) ) {
				add_metadata( MetaTable::META_TYPE, $id, $meta_key, sanitize_text_field( (string) $meta_value ) );
			}
		}

		$ticket = $this->dto( (array) $this->tickets->find( $id ) );
		$key    = $this->access_key( $id );

		/**
		 * A ticket was created (after saving; also for Form Captain and API tickets).
		 *
		 * @param array<string,mixed> $ticket  Ticket DTO (see dto()).
		 * @param array<string,mixed> $context access_url (magic link for the customer, '' without portal page), message (first message text).
		 */
		do_action(
			'support_captain_ticket_created_v1',
			$ticket,
			array(
				'access_url' => $this->access_url( $id, true ),
				'message'    => $body,
			)
		);

		return array(
			'ticket'     => $ticket,
			'access_key' => $key,
			'created'    => true,
		);
	}

	/**
	 * Adds a message to a ticket.
	 *
	 * @param string                         $author_type customer | agent | system
	 * @param array<int,array<string,mixed>> $files       See create().
	 * @return array<string,mixed>|\WP_Error Message DTO.
	 */
	public function reply( int $ticket_id, string $body, string $author_type, ?int $author_id = null, bool $internal = false, array $files = array() ): array|\WP_Error {
		$row = $this->tickets->find( $ticket_id );
		if ( ! $row ) {
			return new \WP_Error( 'ticket_not_found', __( 'Ticket not found.', 'support-captain' ) );
		}
		$body = $this->clean_body( $body );
		if ( '' === $body ) {
			return new \WP_Error( 'missing_message', __( 'Please enter a message.', 'support-captain' ) );
		}
		if ( ! in_array( $author_type, array( 'customer', 'agent', 'system' ), true ) ) {
			return new \WP_Error( 'invalid_request', __( 'Unknown author.', 'support-captain' ) );
		}
		$customer_closed = 'customer' === $author_type && TicketStatus::is_closed( (string) $row['status'] );
		if ( $customer_closed && ! Settings::bool( 'reopen_on_customer_reply' ) ) {
			return new \WP_Error( 'ticket_closed', __( 'This ticket is closed. Please open a new ticket.', 'support-captain' ) );
		}
		$files = $this->attachments->validate( $files, 'customer' === $author_type && ! $author_id );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		// Internal notes are a Pro feature: the core stores them only when an add-on allows it.
		if ( $internal && ! apply_filters( 'support_captain_internal_notes_enabled_v1', false ) ) {
			$internal = false;
		}

		$user        = $author_id ? get_userdata( $author_id ) : false;
		$author_name = $user ? (string) $user->display_name : ( 'customer' === $author_type ? (string) $row['customer_name'] : '' );
		$now         = Clock::now();
		$message_id  = $this->messages->insert(
			array(
				'ticket_id'   => $ticket_id,
				'author_type' => $author_type,
				'author_id'   => $author_id,
				'author_name' => $author_name,
				'body'        => $body,
				'is_internal' => $internal,
				'created_gmt' => $now,
			)
		);
		if ( ! $message_id ) {
			return new \WP_Error( 'storage_failed', __( 'The message could not be saved. Please try again.', 'support-captain' ) );
		}
		$this->attachments->store( $ticket_id, $message_id, $files );

		$update = array( 'updated_gmt' => $now );
		if ( ! $internal ) {
			$update['last_reply_gmt'] = $now;
			$update['last_reply_by']  = $author_type;
		}
		$this->tickets->update( $ticket_id, $update );

		// Status follows the conversation.
		$status = (string) $row['status'];
		if ( ! $internal && 'agent' === $author_type && TicketStatus::OPEN === TicketStatus::base( $status ) ) {
			$this->change_status( $ticket_id, TicketStatus::IN_PROGRESS, $author_id );
		} elseif ( $customer_closed ) {
			$this->change_status( $ticket_id, TicketStatus::OPEN, $author_id );
		}

		$message = $this->message_dto( (array) $this->messages->find( $message_id ) );
		/**
		 * A message was added to a ticket.
		 *
		 * @param array<string,mixed> $message Message DTO.
		 * @param array<string,mixed> $ticket  Ticket DTO after the change.
		 */
		do_action( 'support_captain_reply_added_v1', $message, $this->dto( (array) $this->tickets->find( $ticket_id ) ) );
		return $message;
	}

	public function change_status( int $ticket_id, string $status, ?int $actor_id = null ): true|\WP_Error {
		$row = $this->tickets->find( $ticket_id );
		if ( ! $row ) {
			return new \WP_Error( 'ticket_not_found', __( 'Ticket not found.', 'support-captain' ) );
		}
		if ( ! TicketStatus::exists( $status ) ) {
			return new \WP_Error( 'invalid_status', __( 'Unknown status.', 'support-captain' ) );
		}
		$old = (string) $row['status'];
		if ( $old === $status ) {
			return true;
		}
		$now = Clock::now();
		$this->tickets->update(
			$ticket_id,
			array(
				'status'      => $status,
				'updated_gmt' => $now,
				'closed_gmt'  => TicketStatus::is_closed( $status ) ? $now : null,
			)
		);
		/**
		 * The status of a ticket changed.
		 *
		 * @param int      $ticket_id
		 * @param string   $old
		 * @param string   $new
		 * @param int|null $actor_id User who changed it (null: system or guest).
		 */
		do_action( 'support_captain_ticket_status_changed_v1', $ticket_id, $old, $status, $actor_id );
		return true;
	}

	public function change_priority( int $ticket_id, string $priority ): true|\WP_Error {
		if ( ! array_key_exists( $priority, TicketStatus::priorities() ) ) {
			return new \WP_Error( 'invalid_priority', __( 'Unknown priority.', 'support-captain' ) );
		}
		if ( ! $this->tickets->find( $ticket_id ) ) {
			return new \WP_Error( 'ticket_not_found', __( 'Ticket not found.', 'support-captain' ) );
		}
		$this->tickets->update(
			$ticket_id,
			array(
				'priority'    => $priority,
				'updated_gmt' => Clock::now(),
			)
		);
		return true;
	}

	public function delete( int $ticket_id ): bool {
		$row = $this->tickets->find( $ticket_id );
		if ( ! $row ) {
			return false;
		}
		$this->attachments->delete_for_ticket( $ticket_id );
		$ok = $this->tickets->delete( $ticket_id );
		if ( $ok ) {
			/**
			 * A ticket and its messages were deleted.
			 *
			 * @param int $ticket_id
			 */
			do_action( 'support_captain_ticket_deleted_v1', $ticket_id );
		}
		return $ok;
	}

	/** @return array<string,mixed>|null Ticket DTO. */
	public function get( int $ticket_id ): ?array {
		$row = $this->tickets->find( $ticket_id );
		return $row ? $this->dto( $row ) : null;
	}

	/**
	 * Conversation of a ticket.
	 *
	 * @return array<int,array<string,mixed>> Message DTOs.
	 */
	public function conversation( int $ticket_id, bool $include_internal = false ): array {
		$files = $this->attachments->by_message( $ticket_id );
		return array_map(
			fn( array $row ): array => $this->message_dto( $row, $files[ (int) $row['id'] ] ?? array() ),
			$this->messages->for_ticket( $ticket_id, $include_internal )
		);
	}

	// ---------------------------------------------------------------------
	// Access
	// ---------------------------------------------------------------------

	/** Agents see every ticket (unless an add-on limits them); customers their own (by user ID). */
	public function user_can_view( int $ticket_id, int $user_id ): bool {
		if ( $user_id && $this->agent_can_view( $ticket_id, $user_id ) ) {
			return true;
		}
		$row = $this->tickets->find( $ticket_id );
		return $row && $user_id && (int) $row['customer_user_id'] === $user_id;
	}

	/**
	 * Whether a user may handle this ticket as an agent: the capability, then the filter (Pro: agents
	 * see only their own and their departments' tickets).
	 */
	public function agent_can_view( int $ticket_id, int $user_id ): bool {
		if ( ! $user_id || ! user_can( $user_id, Capabilities::HANDLE_TICKETS ) ) {
			return false;
		}
		/**
		 * Whether an agent may see and handle a ticket (Pro: assignment and departments).
		 *
		 * @param bool $can       Default true.
		 * @param int  $ticket_id
		 * @param int  $user_id
		 */
		return (bool) apply_filters( 'support_captain_agent_can_view_ticket_v1', true, $ticket_id, $user_id );
	}

	/**
	 * Changes priority, department and assignee of a ticket.
	 *
	 * @param array{priority?:string,department?:?string,assignee_id?:?int} $changes Only given keys change.
	 */
	public function update_fields( int $ticket_id, array $changes, ?int $actor_id = null ): true|\WP_Error {
		$row = $this->tickets->find( $ticket_id );
		if ( ! $row ) {
			return new \WP_Error( 'ticket_not_found', __( 'Ticket not found.', 'support-captain' ) );
		}
		$data = array();
		if ( array_key_exists( 'priority', $changes ) ) {
			$priority = (string) $changes['priority'];
			if ( ! array_key_exists( $priority, TicketStatus::priorities() ) ) {
				return new \WP_Error( 'invalid_priority', __( 'Unknown priority.', 'support-captain' ) );
			}
			$data['priority'] = $priority;
		}
		if ( array_key_exists( 'department', $changes ) ) {
			$department         = null === $changes['department'] ? '' : substr( sanitize_text_field( (string) $changes['department'] ), 0, 60 );
			$data['department'] = '' === $department ? null : $department;
		}
		$old_assignee = empty( $row['assignee_id'] ) ? null : (int) $row['assignee_id'];
		$new_assignee = $old_assignee;
		if ( array_key_exists( 'assignee_id', $changes ) ) {
			$new_assignee = empty( $changes['assignee_id'] ) ? null : (int) $changes['assignee_id'];
			if ( null !== $new_assignee && ! user_can( $new_assignee, Capabilities::HANDLE_TICKETS ) ) {
				return new \WP_Error( 'invalid_assignee', __( 'This user cannot handle tickets.', 'support-captain' ) );
			}
			$data['assignee_id'] = $new_assignee;
		}
		if ( array() === $data ) {
			return true;
		}
		$data['updated_gmt'] = Clock::now();
		$this->tickets->update( $ticket_id, $data );
		if ( $old_assignee !== $new_assignee ) {
			/**
			 * The assignee of a ticket changed.
			 *
			 * @param int      $ticket_id
			 * @param int|null $old      Previous assignee (null: nobody).
			 * @param int|null $new      New assignee (null: nobody).
			 * @param int|null $actor_id User who changed it (null: system).
			 */
			do_action( 'support_captain_ticket_assigned_v1', $ticket_id, $old_assignee, $new_assignee, $actor_id );
		}
		return true;
	}

	/**
	 * Magic link key of a ticket: HMAC of the ticket ID and its stored nonce with the site's auth
	 * salt. The database alone does not reveal the key; every mail can carry a valid link, and
	 * rotate_key() invalidates all earlier links at once.
	 */
	public function access_key( int $ticket_id ): string {
		$row = $this->tickets->find( $ticket_id );
		if ( ! $row || '' === (string) $row['access_nonce'] ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', $ticket_id . '|' . $row['access_nonce'], wp_salt( 'auth' ) ), 0, 40 );
	}

	/** Magic link check for guests (timing-safe). */
	public function key_matches( int $ticket_id, string $key ): bool {
		if ( '' === $key ) {
			return false;
		}
		$expected = $this->access_key( $ticket_id );
		return '' !== $expected && hash_equals( $expected, $key );
	}

	/** New nonce: all earlier magic links stop working. Returns the new key. */
	public function rotate_key( int $ticket_id ): ?string {
		if ( ! $this->tickets->find( $ticket_id ) ) {
			return null;
		}
		$this->tickets->update( $ticket_id, array( 'access_nonce' => self::new_nonce() ) );
		return $this->access_key( $ticket_id );
	}

	/** URL of the ticket in the portal, optionally with the magic link key; '' without portal page. */
	public function access_url( int $ticket_id, bool $with_key = false ): string {
		$page = Settings::int( 'portal_page_id' );
		$url  = $page ? get_permalink( $page ) : false;
		if ( ! $url ) {
			return '';
		}
		$args = array( 'sc_ticket' => $ticket_id );
		if ( $with_key ) {
			$key = $this->access_key( $ticket_id );
			if ( '' !== $key ) {
				$args['sc_key'] = $key;
			}
		}
		return add_query_arg( $args, $url );
	}

	public static function new_nonce(): string {
		return wp_generate_password( 32, false, false );
	}

	// ---------------------------------------------------------------------
	// Output shapes (public contract v1, docs/spec/api-v1.md)
	// ---------------------------------------------------------------------

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function dto( array $row ): array {
		$id = (int) ( $row['id'] ?? 0 );
		return array(
			'contract'         => SUPPORT_CAPTAIN_CONTRACT_VERSION,
			'id'               => $id,
			'number'           => self::number( $id ),
			'subject'          => (string) ( $row['subject'] ?? '' ),
			'status'           => (string) ( $row['status'] ?? '' ),
			'status_base'      => TicketStatus::base( (string) ( $row['status'] ?? '' ) ),
			'priority'         => (string) ( $row['priority'] ?? '' ),
			'department'       => isset( $row['department'] ) ? (string) $row['department'] : null,
			'customer_user_id' => isset( $row['customer_user_id'] ) ? (int) $row['customer_user_id'] : null,
			'customer_email'   => (string) ( $row['customer_email'] ?? '' ),
			'customer_name'    => (string) ( $row['customer_name'] ?? '' ),
			'assignee_id'      => isset( $row['assignee_id'] ) ? (int) $row['assignee_id'] : null,
			'source'           => (string) ( $row['source'] ?? '' ),
			'form_id'          => isset( $row['form_id'] ) ? (int) $row['form_id'] : null,
			'entry_id'         => isset( $row['entry_id'] ) ? (int) $row['entry_id'] : null,
			'last_reply_by'    => (string) ( $row['last_reply_by'] ?? '' ),
			'created_gmt'      => Clock::iso( $row['created_gmt'] ?? null ),
			'updated_gmt'      => Clock::iso( $row['updated_gmt'] ?? null ),
			'last_reply_gmt'   => Clock::iso( $row['last_reply_gmt'] ?? null ),
			'closed_gmt'       => Clock::iso( $row['closed_gmt'] ?? null ),
		);
	}

	/**
	 * @param array<string,mixed>                  $row
	 * @param array<int,array<string,mixed>>|null $attachments Preloaded attachment DTOs (null: load).
	 * @return array<string,mixed>
	 */
	public function message_dto( array $row, ?array $attachments = null ): array {
		return array(
			'id'          => (int) ( $row['id'] ?? 0 ),
			'ticket_id'   => (int) ( $row['ticket_id'] ?? 0 ),
			'author_type' => (string) ( $row['author_type'] ?? '' ),
			'author_id'   => isset( $row['author_id'] ) ? (int) $row['author_id'] : null,
			'author_name' => (string) ( $row['author_name'] ?? '' ),
			'body'        => (string) ( $row['body'] ?? '' ),
			'is_internal' => ! empty( $row['is_internal'] ),
			'created_gmt' => Clock::iso( $row['created_gmt'] ?? null ),
			'attachments' => $attachments ?? $this->attachments->for_message( (int) ( $row['id'] ?? 0 ) ),
		);
	}

	/** Display number of a ticket, e.g. "#123". Filter: support_captain_ticket_number_v1. */
	public static function number( int $id ): string {
		return (string) apply_filters( 'support_captain_ticket_number_v1', '#' . $id, $id );
	}

	private function clean_subject( string $subject ): string {
		$subject = trim( sanitize_text_field( $subject ) );
		return mb_substr( $subject, 0, self::MAX_SUBJECT );
	}

	/** Plain text; shown escaped with line breaks (see Support\Format::message()). */
	private function clean_body( string $body ): string {
		$body = trim( sanitize_textarea_field( $body ) );
		return mb_substr( $body, 0, self::MAX_BODY );
	}
}
