<?php
/**
 * Data access for ticket messages (the conversation, including the first message).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Database\Tables;

final class MessageRepository {

	private function table(): string {
		return Tables::name( Tables::MESSAGES );
	}

	/** @param array{ticket_id:int,author_type:string,author_id?:int|null,author_name?:string,body:string,is_internal?:int|bool,created_gmt:string} $data */
	public function insert( array $data ): int {
		global $wpdb;
		$row = array(
			'ticket_id'   => (int) $data['ticket_id'],
			'author_type' => (string) $data['author_type'],
			'author_id'   => isset( $data['author_id'] ) ? (int) $data['author_id'] : null,
			'author_name' => (string) ( $data['author_name'] ?? '' ),
			'body'        => (string) $data['body'],
			'is_internal' => empty( $data['is_internal'] ) ? 0 : 1,
			'created_gmt' => (string) $data['created_gmt'],
		);
		if ( false === $wpdb->insert( $this->table(), $row ) ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Messages of a ticket, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function for_ticket( int $ticket_id, bool $include_internal = false ): array {
		global $wpdb;
		$sql  = "SELECT * FROM {$this->table()} WHERE ticket_id = %d" . ( $include_internal ? '' : ' AND is_internal = 0' ) . ' ORDER BY created_gmt ASC, id ASC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $ticket_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/** @return array<string,mixed>|null */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/** Replaces the text of all messages of a ticket (privacy erasure). */
	public function anonymize_ticket( int $ticket_id, string $replacement ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			array(
				'body'        => $replacement,
				'author_name' => '',
			),
			array(
				'ticket_id'   => $ticket_id,
				'author_type' => 'customer',
			)
		);
	}
}
