<?php
/**
 * Data access for ticket attachments (metadata only; the files live in the private upload folder).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Database\Tables;

final class AttachmentRepository {

	private function table(): string {
		return Tables::name( Tables::ATTACHMENTS );
	}

	/** @param array{ticket_id:int,message_id:int,file_name:string,stored_name:string,mime:string,size:int,created_gmt:string} $data */
	public function insert( array $data ): int {
		global $wpdb;
		if ( false === $wpdb->insert( $this->table(), $data ) ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/** @return array<string,mixed>|null */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/** @return array<int,array<string,mixed>> */
	public function for_ticket( int $ticket_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE ticket_id = %d ORDER BY id ASC", $ticket_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/** @return array<int,array<string,mixed>> */
	public function for_message( int $message_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE message_id = %d ORDER BY id ASC", $message_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), array( 'id' => $id ) );
	}
}
