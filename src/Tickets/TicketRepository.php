<?php
/**
 * Data access for tickets. Only $wpdb->prepare(), table names from Database\Tables.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Database\Tables;

final class TicketRepository {

	/** Columns that may be written through insert()/update(). */
	private const COLUMNS = array(
		'subject',
		'status',
		'priority',
		'department',
		'customer_user_id',
		'customer_email',
		'customer_name',
		'assignee_id',
		'access_nonce',
		'source',
		'source_ref',
		'form_id',
		'entry_id',
		'last_reply_by',
		'created_gmt',
		'updated_gmt',
		'last_reply_gmt',
		'closed_gmt',
	);

	private function table(): string {
		return Tables::name( Tables::TICKETS );
	}

	/** @param array<string,mixed> $data */
	public function insert( array $data ): int {
		global $wpdb;
		$row = array_intersect_key( $data, array_flip( self::COLUMNS ) );
		if ( false === $wpdb->insert( $this->table(), $row ) ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/** @param array<string,mixed> $data */
	public function update( int $id, array $data ): bool {
		global $wpdb;
		$row = array_intersect_key( $data, array_flip( self::COLUMNS ) );
		if ( array() === $row ) {
			return true;
		}
		return false !== $wpdb->update( $this->table(), $row, array( 'id' => $id ) );
	}

	/** @return array<string,mixed>|null */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/** @return array<string,mixed>|null */
	public function find_by_source_ref( string $ref ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE source_ref = %s", $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	public function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( Tables::name( Tables::MESSAGES ), array( 'ticket_id' => $id ) );
		$wpdb->delete( Tables::name( Tables::META ), array( 'sc_ticket_id' => $id ) );
		return (bool) $wpdb->delete( $this->table(), array( 'id' => $id ) );
	}

	/**
	 * Lists tickets.
	 *
	 * `department` is a department or a list ('' or an empty list: tickets without department),
	 * `unassigned` true limits to tickets without assignee, `scope` (array{assignee_id:int,
	 * departments:string[], unassigned:bool}) limits to what one agent may see (Pro).
	 *
	 * @param array{status?:string[],customer_user_id?:int,customer_email?:string,assignee_id?:int,unassigned?:bool,department?:string|string[],scope?:array<string,mixed>,search?:string,orderby?:string,order?:string,per_page?:int,page?:int} $args
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function query( array $args = array() ): array {
		global $wpdb;
		[ $where, $params ] = $this->where( $args );

		$orderby = in_array( $args['orderby'] ?? '', array( 'id', 'subject', 'status', 'priority', 'created_gmt', 'updated_gmt', 'last_reply_gmt' ), true ) ? $args['orderby'] : 'last_reply_gmt';
		$order   = 'ASC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		$per     = max( 1, min( 200, (int) ( $args['per_page'] ?? 20 ) ) );
		$page    = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset  = ( $page - 1 ) * $per;

		$sql_where = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$total_sql = "SELECT COUNT(*) FROM {$this->table()} {$sql_where}";
		$items_sql = "SELECT * FROM {$this->table()} {$sql_where} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d";

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $total_sql, $params ) ) : $wpdb->get_var( $total_sql ) );
		$items = $wpdb->get_results( $wpdb->prepare( $items_sql, array_merge( $params, array( $per, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Number of tickets per status.
	 *
	 * @param array<string,mixed> $args Same filters as query() without status.
	 * @return array<string,int>
	 */
	public function count_by_status( array $args = array() ): array {
		global $wpdb;
		unset( $args['status'] );
		[ $where, $params ] = $this->where( $args );
		$sql_where          = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$sql                = "SELECT status, COUNT(*) AS n FROM {$this->table()} {$sql_where} GROUP BY status";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array{0:string[],1:array<int,mixed>}
	 */
	private function where( array $args ): array {
		global $wpdb;
		$where  = array();
		$params = array();
		if ( ! empty( $args['status'] ) && is_array( $args['status'] ) ) {
			$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $args['status'] ), '%s' ) ) . ')';
			$params  = array_merge( $params, array_values( array_map( 'strval', $args['status'] ) ) );
		}
		if ( isset( $args['customer_user_id'] ) ) {
			$where[]  = 'customer_user_id = %d';
			$params[] = (int) $args['customer_user_id'];
		}
		if ( isset( $args['customer_email'] ) ) {
			$where[]  = 'customer_email = %s';
			$params[] = (string) $args['customer_email'];
		}
		if ( isset( $args['assignee_id'] ) ) {
			$where[]  = 'assignee_id = %d';
			$params[] = (int) $args['assignee_id'];
		}
		if ( ! empty( $args['unassigned'] ) ) {
			$where[] = '(assignee_id IS NULL OR assignee_id = 0)';
		}
		if ( isset( $args['department'] ) ) {
			$departments = self::strings( $args['department'] );
			if ( array() === $departments ) {
				$where[] = "(department IS NULL OR department = '')";
			} else {
				$where[] = 'department IN (' . implode( ',', array_fill( 0, count( $departments ), '%s' ) ) . ')';
				$params  = array_merge( $params, $departments );
			}
		}
		if ( isset( $args['scope'] ) && is_array( $args['scope'] ) ) {
			// Visibility of one agent: tickets assigned to them, of their departments and (optionally)
			// unassigned tickets without department; joined with OR, the result with AND.
			$or          = array( 'assignee_id = %d' );
			$params[]    = (int) ( $args['scope']['assignee_id'] ?? 0 );
			$departments = self::strings( $args['scope']['departments'] ?? array() );
			if ( array() !== $departments ) {
				$or[]   = 'department IN (' . implode( ',', array_fill( 0, count( $departments ), '%s' ) ) . ')';
				$params = array_merge( $params, $departments );
			}
			if ( ! empty( $args['scope']['unassigned'] ) ) {
				$or[] = "((assignee_id IS NULL OR assignee_id = 0) AND (department IS NULL OR department = ''))";
			}
			$where[] = '(' . implode( ' OR ', $or ) . ')';
		}
		if ( ! empty( $args['search'] ) ) {
			$search = trim( (string) $args['search'] );
			if ( preg_match( '/^#?(\d+)$/', $search, $m ) ) {
				$where[]  = 'id = %d';
				$params[] = (int) $m[1];
			} else {
				$like     = '%' . $wpdb->esc_like( $search ) . '%';
				$where[]  = '(subject LIKE %s OR customer_email LIKE %s OR customer_name LIKE %s)';
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
			}
		}
		return array( $where, $params );
	}

	/**
	 * Non-empty strings of a value or a list.
	 *
	 * @return string[]
	 */
	private static function strings( mixed $value ): array {
		return array_values( array_filter( array_map( 'strval', (array) $value ), static fn( string $item ): bool => '' !== $item ) );
	}
}
