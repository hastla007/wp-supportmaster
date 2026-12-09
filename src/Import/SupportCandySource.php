<?php
/**
 * Reads tickets of SupportCandy (version 3) from its own tables (works while SupportCandy is
 * inactive).
 *
 * Checked against the SupportCandy source (version 3.5.8, class-wpsc-installation.php and
 * includes/models):
 * - `psmsc_tickets`: `subject`, `customer` (→ `psmsc_customers`), `status` and `priority` (IDs of
 *   `psmsc_statuses` / `psmsc_priorities`), `assigned_agent` (agent IDs separated by `|`),
 *   `date_created`, `date_closed`, `is_active` (0 = deleted).
 * - `psmsc_threads`: `ticket`, `customer` (author), `type` `report` (first message), `reply`,
 *   `note` (internal) or `log` (history), `body` (HTML), `attachments` (IDs separated by `|`),
 *   `is_active`.
 * - `psmsc_customers`: `user` (WordPress user, 0 for guests), `name`, `email`. Agents also have a
 *   customer record: `psmsc_agents.customer`, with `user` and `is_agentgroup`.
 * - `psmsc_attachments`: `name`, `file_path` relative to the uploads folder (`/wpsc/…`).
 * - Closed status and the status after an agent reply are settings (`wpsc-gs-general`:
 *   `close-ticket-status`, `ticket-status-after-agent-reply`; defaults 4 and 2).
 * - Dates are GMT (PHP DateTime in WordPress runs in UTC; SupportCandy converts to the site time
 *   zone only for display).
 *
 * - Archived tickets: SupportCandy moves a ticket with its threads into `psmsc_archived_tickets`
 *   and `psmsc_archived_threads` (`CREATE TABLE … LIKE` the live tables, rows copied with
 *   `INSERT … SELECT *`, class-wpsc-archive-ticket.php). Same columns, and the ID stays: a ticket
 *   lives in exactly one of the two tables, so `source_ref` stays `supportcandy:<id>`. Imported
 *   archived tickets get the ticket meta `import_archived` = `1`.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

use SupportCaptain\Tickets\TicketStatus;

final class SupportCandySource extends TicketSource {

	public const ID = 'supportcandy';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'SupportCandy';
	}

	public function count(): int {
		global $wpdb;
		$count = 0;
		foreach ( $this->tables() as $tables ) {
			$count += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$tables[0]} WHERE is_active = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
		}
		return $count;
	}

	/** @return int[] */
	protected function ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		$ids = array();
		foreach ( $this->tables() as $tables ) {
			$ids = array_merge( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}{$tables[0]} WHERE is_active = 1 AND id > %d ORDER BY id ASC LIMIT %d", $after_id, $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}

	/**
	 * Existing ticket tables with their thread tables: live tickets, then archived tickets.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private function tables(): array {
		$out = array();
		foreach ( array( array( 'psmsc_tickets', 'psmsc_threads' ), array( 'psmsc_archived_tickets', 'psmsc_archived_threads' ) ) as $tables ) {
			if ( self::table_exists( $tables[0] ) && self::table_exists( $tables[1] ) ) {
				$out[] = $tables;
			}
		}
		return $out;
	}

	/** @return array<string,mixed>|null */
	public function read( int $id ): ?array {
		global $wpdb;
		$ticket  = null;
		$threads = 'psmsc_threads';
		foreach ( $this->tables() as $tables ) {
			$ticket = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}{$tables[0]} WHERE id = %d AND is_active = 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
			if ( $ticket ) {
				$threads = $tables[1];
				break;
			}
		}
		if ( ! $ticket ) {
			return null;
		}
		$archived = 'psmsc_archived_threads' === $threads;
		$customer = $this->customer( (int) $ticket->customer );
		$created  = self::valid_date( $ticket->date_created ) ? (string) $ticket->date_created : gmdate( 'Y-m-d H:i:s' );

		$messages = array();
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}{$threads} WHERE ticket = %d AND is_active = 1 AND type IN ('report','reply','note') ORDER BY date_created ASC, id ASC", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table names.
		foreach ( $rows as $thread ) {
			$author     = (int) $thread->customer === (int) $ticket->customer ? $customer : $this->customer( (int) $thread->customer );
			$is_agent   = 'note' === $thread->type || ( (int) $thread->customer !== (int) $ticket->customer && $this->is_agent( (int) $thread->customer ) );
			$messages[] = array(
				'author_type' => $is_agent ? 'agent' : 'customer',
				'author_id'   => $author['user_id'],
				'author_name' => $author['name'],
				'body'        => TicketImporter::html_to_text( (string) $thread->body ),
				'created_gmt' => self::valid_date( $thread->date_created ) ? (string) $thread->date_created : $created,
				'internal'    => 'note' === $thread->type,
				'files'       => $this->files( (string) $thread->attachments ),
			);
		}

		$settings   = get_option( 'wpsc-gs-general' );
		$settings   = is_array( $settings ) ? $settings : array();
		$closed_id  = (int) ( $settings['close-ticket-status'] ?? 4 );
		$replied_id = (int) ( $settings['ticket-status-after-agent-reply'] ?? 2 );
		$status_id  = (int) $ticket->status;
		$status     = $closed_id === $status_id ? TicketStatus::CLOSED : ( $replied_id === $status_id ? TicketStatus::IN_PROGRESS : TicketStatus::OPEN );
		$priority   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}psmsc_priorities WHERE id = %d", (int) $ticket->priority ) );
		$agents     = $this->agents( (string) $ticket->assigned_agent );

		return array(
			'source_ref'       => self::ID . ':' . $id,
			'source'           => 'import',
			'subject'          => (string) $ticket->subject,
			'status'           => $status,
			'priority'         => '' !== $priority ? self::priority_from_text( $priority ) : 'normal',
			'customer_user_id' => $customer['user_id'],
			'customer_email'   => $customer['email'],
			'customer_name'    => $customer['name'],
			'assignee_id'      => $agents['user_id'],
			'created_gmt'      => $created,
			'closed_gmt'       => self::valid_date( $ticket->date_closed ) ? (string) $ticket->date_closed : null,
			'meta'             => array(
				'import_status'   => (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}psmsc_statuses WHERE id = %d", $status_id ) ),
				'import_priority' => $priority,
				'import_agent'    => $agents['label'],
				'import_archived' => $archived ? '1' : '',
			),
			'messages'         => $messages,
		);
	}

	/** @return array{name:string,email:string,user_id:int|null} */
	private function customer( int $id ): array {
		global $wpdb;
		$row     = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT user, name, email FROM {$wpdb->prefix}psmsc_customers WHERE id = %d", $id ) ) : null;
		$user_id = $row ? (int) $row->user : 0;
		return array(
			'name'    => $row ? (string) $row->name : '',
			'email'   => $row ? (string) $row->email : '',
			'user_id' => $user_id && get_userdata( $user_id ) ? $user_id : null,
		);
	}

	/** Whether a customer record belongs to an agent (also former agents). */
	private function is_agent( int $customer_id ): bool {
		global $wpdb;
		return $customer_id > 0 && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}psmsc_agents WHERE customer = %d AND is_agentgroup = 0 LIMIT 1", $customer_id ) );
	}

	/**
	 * First assigned agent with a WordPress account, and the names of all assigned agents.
	 *
	 * @return array{user_id:int|null,label:string}
	 */
	private function agents( string $assigned ): array {
		global $wpdb;
		$user_id = null;
		$names   = array();
		foreach ( array_filter( array_map( 'intval', explode( '|', $assigned ) ) ) as $agent_id ) {
			$agent = $wpdb->get_row( $wpdb->prepare( "SELECT user, name, is_agentgroup FROM {$wpdb->prefix}psmsc_agents WHERE id = %d", $agent_id ) );
			if ( ! $agent ) {
				continue;
			}
			$names[] = (string) $agent->name;
			if ( null === $user_id && ! (int) $agent->is_agentgroup && (int) $agent->user && get_userdata( (int) $agent->user ) ) {
				$user_id = (int) $agent->user;
			}
		}
		return array(
			'user_id' => $user_id,
			'label'   => implode( ', ', $names ),
		);
	}

	/** @return array<int,array{name:string,path:string}> */
	private function files( string $ids ): array {
		global $wpdb;
		$out     = array();
		$basedir = wp_upload_dir( null, false )['basedir'];
		foreach ( array_filter( array_map( 'intval', explode( '|', $ids ) ) ) as $attachment_id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT name, file_path FROM {$wpdb->prefix}psmsc_attachments WHERE id = %d", $attachment_id ) );
			if ( $row ) {
				$relative = ltrim( (string) $row->file_path, '/' );
				$out[]    = array(
					'name' => (string) $row->name,
					'path' => str_contains( $relative, '..' ) ? '' : $basedir . '/' . $relative,
				);
			}
		}
		return $out;
	}
}
