<?php
/**
 * Reads tickets of Fluent Support from its own tables (works while Fluent Support is inactive).
 *
 * Checked against the Fluent Support source (version 2.5.1, database/Migrations and app/Models):
 * - `fs_tickets`: subject `title`, first message `content` (HTML), customer `customer_id` and
 *   agent `agent_id` (both point to `fs_persons`), `status` (`new`, `active`, `closed`; Pro adds
 *   more through a filter), `priority` (`normal`, `medium`, `critical`), `resolved_at`.
 * - `fs_conversations`: replies of a ticket, `person_id`, `conversation_type` `response` (public),
 *   `note` (internal), `internal_info` (activity log), `draft_response` and `schedule` (not sent).
 * - `fs_persons`: customers and agents (`person_type`), name, e-mail, WordPress `user_id`.
 * - `fs_attachments`: files with `ticket_id`, `conversation_id` (empty for the first message),
 *   absolute `file_path`, `driver` (`local` or a cloud storage such as `dropbox`, `google_drive`,
 *   `amazon_s3`, `cloudflare_r2`) and `status` (`active`). A cloud driver stores the remote
 *   location in `full_url` (StorageDriverInterface::upload(), FileUploadHandler); for drivers
 *   without a registered class Fluent Support itself redirects to `full_url`
 *   (StorageManager::serve()). Such a URL is handed to the importer, which downloads it when it
 *   is publicly readable (shared links); private buckets answer with an error and the file is
 *   skipped.
 * - All dates are site-local time (current_time('mysql') and wp_timezone()), not GMT.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

use SupportCaptain\Tickets\TicketStatus;

final class FluentSupportSource extends TicketSource {

	public const ID = 'fluent_support';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Fluent Support';
	}

	public function count(): int {
		global $wpdb;
		if ( ! self::table_exists( 'fs_tickets' ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}fs_tickets" );
	}

	/** @return int[] */
	protected function ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		if ( ! self::table_exists( 'fs_tickets' ) ) {
			return array();
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}fs_tickets WHERE id > %d ORDER BY id ASC LIMIT %d", $after_id, $limit ) ) );
	}

	/** @return array<string,mixed>|null */
	public function read( int $id ): ?array {
		global $wpdb;
		$ticket = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}fs_tickets WHERE id = %d", $id ) );
		if ( ! $ticket ) {
			return null;
		}
		$customer = $this->person( (int) $ticket->customer_id );
		$agent    = $this->person( (int) $ticket->agent_id );
		$created  = self::local_to_gmt( $ticket->created_at ) ?: gmdate( 'Y-m-d H:i:s' );

		$messages = array(
			array(
				'author_type' => 'customer',
				'author_id'   => $customer['user_id'],
				'author_name' => $customer['name'],
				'body'        => TicketImporter::html_to_text( (string) $ticket->content ),
				'created_gmt' => $created,
				'files'       => $this->files( $id, 0 ),
			),
		);
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}fs_conversations WHERE ticket_id = %d AND conversation_type IN ('response','note') ORDER BY created_at ASC, id ASC", $id ) );
		foreach ( $rows as $row ) {
			$person     = $this->person( (int) $row->person_id );
			$messages[] = array(
				'author_type' => 'agent' === $person['type'] ? 'agent' : 'customer',
				'author_id'   => $person['user_id'],
				'author_name' => $person['name'],
				'body'        => TicketImporter::html_to_text( (string) $row->content ),
				'created_gmt' => self::local_to_gmt( $row->created_at ) ?: $created,
				'internal'    => 'note' === $row->conversation_type,
				'files'       => $this->files( $id, (int) $row->id ),
			);
		}

		$status = match ( (string) $ticket->status ) {
			'closed' => TicketStatus::CLOSED,
			'active' => TicketStatus::IN_PROGRESS,
			default  => TicketStatus::OPEN,
		};

		return array(
			'source_ref'       => self::ID . ':' . $id,
			'source'           => 'import',
			'subject'          => (string) $ticket->title,
			'status'           => $status,
			'priority'         => 'critical' === (string) $ticket->priority ? 'high' : 'normal',
			'customer_user_id' => $customer['user_id'],
			'customer_email'   => $customer['email'],
			'customer_name'    => $customer['name'],
			'assignee_id'      => $agent['user_id'],
			'created_gmt'      => $created,
			'closed_gmt'       => self::local_to_gmt( $ticket->resolved_at ) ?: null,
			'meta'             => array(
				'import_status'   => (string) $ticket->status,
				'import_priority' => (string) $ticket->priority,
				'import_agent'    => $agent['label'],
			),
			'messages'         => $messages,
		);
	}

	/** @return array{type:string,name:string,email:string,user_id:int|null,label:string} */
	private function person( int $id ): array {
		global $wpdb;
		$row = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT person_type, first_name, last_name, email, user_id FROM {$wpdb->prefix}fs_persons WHERE id = %d", $id ) ) : null;
		if ( ! $row ) {
			return array(
				'type'    => '',
				'name'    => '',
				'email'   => '',
				'user_id' => null,
				'label'   => '',
			);
		}
		$name    = trim( $row->first_name . ' ' . $row->last_name );
		$user_id = (int) $row->user_id;
		return array(
			'type'    => (string) $row->person_type,
			'name'    => $name,
			'email'   => (string) $row->email,
			'user_id' => $user_id && get_userdata( $user_id ) ? $user_id : null,
			'label'   => trim( $name . ( $row->email ? ' (' . $row->email . ')' : '' ) ),
		);
	}

	/**
	 * Files of the first message (conversation 0) or of a reply. Files in a cloud storage have no
	 * local path but may have a public URL (`full_url`); the importer tries to download it and
	 * counts the file as skipped otherwise.
	 *
	 * @return array<int,array{name:string,path:string,url?:string}> `url` only for cloud files ('' without a usable URL).
	 */
	private function files( int $ticket_id, int $conversation_id ): array {
		global $wpdb;
		$where = $conversation_id ? $wpdb->prepare( 'conversation_id = %d', $conversation_id ) : '(conversation_id IS NULL OR conversation_id = 0)';
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT title, file_path, full_url, driver FROM {$wpdb->prefix}fs_attachments WHERE ticket_id = %d AND status = 'active' AND ", $ticket_id ) . $where . ' ORDER BY id ASC' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is prepared above.
		$out   = array();
		foreach ( $rows as $row ) {
			$local = 'local' === $row->driver;
			$file  = array(
				'name' => (string) ( $row->title ?: wp_basename( (string) $row->file_path ) ),
				'path' => $local ? (string) $row->file_path : '',
			);
			$url   = trim( (string) $row->full_url );
			if ( ! $local ) {
				$file['url'] = preg_match( '#^https?://#i', $url ) ? $url : '';
			}
			$out[] = $file;
		}
		return $out;
	}
}
