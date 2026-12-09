<?php
/**
 * Public contract API v1 (docs/spec/api-v1.md). Thin wrappers for add-ons, connectors and
 * the Captain Suite. Classes, tables and options of Support Captain are internal.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

use SupportCaptain\KnowledgeBase\Search;
use SupportCaptain\Plugin;
use SupportCaptain\Tickets\TicketService;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'support_captain_contract_version' ) ) {

	function support_captain_contract_version(): string {
		return SUPPORT_CAPTAIN_CONTRACT_VERSION;
	}

	/**
	 * Creates a ticket from trusted server code (no nonce, no rate limit).
	 *
	 * @param array<string,mixed> $data subject, message, email, name, user_id, priority, department, source, source_ref (idempotency), form_id, entry_id
	 * @return array{ticket:array<string,mixed>,access_key:?string,created:bool}|WP_Error
	 */
	function support_captain_create_ticket_v1( array $data ): array|WP_Error {
		if ( empty( $data['source'] ) ) {
			$data['source'] = 'api';
		}
		return Plugin::instance()->get( TicketService::class )->create( $data );
	}

	/**
	 * Ticket DTO, optionally with the conversation (without internal notes unless asked).
	 *
	 * @return array<string,mixed>|null
	 */
	function support_captain_get_ticket_v1( int $ticket_id, bool $with_messages = false, bool $include_internal = false ): ?array {
		$service = Plugin::instance()->get( TicketService::class );
		$ticket  = $service->get( $ticket_id );
		if ( null !== $ticket && $with_messages ) {
			$ticket['messages'] = $service->conversation( $ticket_id, $include_internal );
		}
		return $ticket;
	}

	/**
	 * Adds a message. $author_type: customer | agent | system. $files: list of
	 * array{name:string,path:string} (local files) or normalized uploads.
	 *
	 * @param array<int,array<string,mixed>> $files
	 * @return array<string,mixed>|WP_Error Message DTO.
	 */
	function support_captain_add_reply_v1( int $ticket_id, string $message, string $author_type = 'system', ?int $author_id = null, bool $internal = false, array $files = array() ): array|WP_Error {
		return Plugin::instance()->get( TicketService::class )->reply( $ticket_id, $message, $author_type, $author_id, $internal, $files );
	}

	/** One value of a ticket's meta ('' if not set). */
	function support_captain_get_ticket_meta_v1( int $ticket_id, string $key ): string {
		return (string) get_metadata( \SupportCaptain\Database\MetaTable::META_TYPE, $ticket_id, $key, true );
	}

	/** Sets a ticket meta value (keys `^[a-z0-9_]{1,64}$`). */
	function support_captain_update_ticket_meta_v1( int $ticket_id, string $key, string $value ): bool {
		if ( ! preg_match( '/^[a-z0-9_]{1,64}$/', $key ) ) {
			return false;
		}
		return (bool) update_metadata( \SupportCaptain\Database\MetaTable::META_TYPE, $ticket_id, $key, $value );
	}

	/**
	 * Changes priority, department and/or assignee of a ticket (only the given keys).
	 * `assignee_id` null or 0 removes the assignee; the user needs the capability to handle tickets.
	 *
	 * @param array{priority?:string,department?:?string,assignee_id?:?int} $changes
	 */
	function support_captain_update_ticket_v1( int $ticket_id, array $changes, ?int $actor_id = null ): true|WP_Error {
		return Plugin::instance()->get( TicketService::class )->update_fields( $ticket_id, $changes, $actor_id );
	}

	/** Whether a user may see and handle a ticket as an agent (capability and add-on rules). */
	function support_captain_user_can_handle_ticket_v1( int $ticket_id, int $user_id ): bool {
		return Plugin::instance()->get( TicketService::class )->agent_can_view( $ticket_id, $user_id );
	}

	function support_captain_set_status_v1( int $ticket_id, string $status, ?int $actor_id = null ): true|WP_Error {
		return Plugin::instance()->get( TicketService::class )->change_status( $ticket_id, $status, $actor_id );
	}

	/**
	 * Searches the knowledge base (published, visible articles).
	 *
	 * @return array<int,array{id:int,title:string,url:string,excerpt:string,category:string}>
	 */
	function support_captain_search_kb_v1( string $term, int $limit = 5, string $origin = 'search' ): array {
		return Plugin::instance()->get( Search::class )->search( $term, $limit, $origin );
	}

	/**
	 * Files that pass the attachment rules of the settings (enabled, guests, number, size, type and
	 * content), checked one by one: a bad file is left out instead of rejecting the others. Input and
	 * output: list of array{name:string,path:string} (local files the calling code vouches for).
	 *
	 * @param array<int,array<string,mixed>> $files
	 * @return array<int,array<string,mixed>>
	 */
	function support_captain_filter_attachments_v1( array $files, bool $guest = true ): array {
		$local = array_values(
			array_filter(
				$files,
				static fn( $file ): bool => is_array( $file ) && isset( $file['path'] ) && is_string( $file['path'] )
			)
		);
		return Plugin::instance()->get( \SupportCaptain\Tickets\Attachments::class )->filter_valid( $local, $guest );
	}

	/** Portal URL of a ticket; with $with_key the magic link for guests. '' without portal page. */
	function support_captain_ticket_url_v1( int $ticket_id, bool $with_key = false ): string {
		return Plugin::instance()->get( TicketService::class )->access_url( $ticket_id, $with_key );
	}

	/**
	 * The core IMAP client for a mailbox config (keys of support_captain_mailboxes_v1), without the
	 * filter support_captain_mail_transport_v1. With `auth` = `xoauth2` it logs in with the OAuth 2.0
	 * access token in `password` (Gmail, Microsoft 365). For add-ons that refresh a token and then
	 * hand the client back through the transport filter.
	 *
	 * @param array<string,mixed> $mailbox
	 */
	function support_captain_imap_transport_v1( array $mailbox ): \SupportCaptain\Mail\MailboxTransport {
		return \SupportCaptain\Mail\Inbox::imap( $mailbox );
	}
}
