<?php
/**
 * Base of the ticket sources (other help desks). A source only reads: it finds its tickets by ID,
 * turns one into the plain array of TicketImporter::import() and leaves writing to the importer.
 * The data is read straight from the tables of the other plugin, so it may be inactive.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

abstract class TicketSource {

	public function __construct( protected TicketImporter $importer ) {}

	/** Technical ID of the source (form value, prefix of source_ref). */
	abstract public function id(): string;

	/** Name of the other help desk. */
	abstract public function label(): string;

	/** Number of tickets that can be imported (0 if the help desk is not installed). */
	abstract public function count(): int;

	/**
	 * IDs of the next tickets after an ID, ascending.
	 *
	 * @return int[]
	 */
	abstract protected function ids_after( int $after_id, int $limit ): array;

	/** @return array<string,mixed>|null Input for TicketImporter::import(). */
	abstract public function read( int $id ): ?array;

	/**
	 * Imports the next tickets after an ID.
	 *
	 * @return array{last_id:int,done:bool,imported:int,skipped:int,failed:int,files_skipped:int,files_downloaded:int,files_remote_skipped:int}
	 */
	public function run_batch( int $after_id, int $limit ): array {
		$ids    = array_map( 'intval', $this->ids_after( $after_id, $limit ) );
		$result = array(
			'last_id'              => $after_id,
			'done'                 => count( $ids ) < $limit,
			'imported'             => 0,
			'skipped'              => 0,
			'failed'               => 0,
			'files_skipped'        => 0,
			'files_downloaded'     => 0,
			'files_remote_skipped' => 0,
		);
		foreach ( $ids as $id ) {
			$data = $this->read( $id );
			$res  = null !== $data ? $this->importer->import( $data ) : array(
				'status'        => 'failed',
				'files_skipped' => 0,
			);
			++$result[ $res['status'] ];
			foreach ( array( 'files_skipped', 'files_downloaded', 'files_remote_skipped' ) as $counter ) {
				$result[ $counter ] += (int) ( $res[ $counter ] ?? 0 );
			}
			$result['last_id'] = $id;
		}
		return $result;
	}

	/** Whether a table of the other plugin exists (name without prefix). */
	protected static function table_exists( string $table ): bool {
		global $wpdb;
		$name = $wpdb->prefix . $table;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
	}

	/** Maps a priority name of another help desk to low / normal / high. */
	protected static function priority_from_text( string $text ): string {
		$text = strtolower( $text );
		if ( preg_match( '/high|urgent|critical|hoch|dringend|kritisch/', $text ) ) {
			return 'high';
		}
		if ( preg_match( '/low|niedrig|gering/', $text ) ) {
			return 'low';
		}
		return 'normal';
	}

	/** GMT from a site-local date; '' for empty or zero dates. */
	protected static function local_to_gmt( ?string $date ): string {
		return self::valid_date( $date ) ? get_gmt_from_date( (string) $date ) : '';
	}

	/** Whether a date is set (not empty and not zero). */
	protected static function valid_date( ?string $date ): bool {
		return null !== $date && '' !== $date && ! str_starts_with( $date, '0000-00-00' );
	}

	/**
	 * Files on disk for the importer; missing files are kept so the importer counts them as skipped.
	 *
	 * @return array<int,array{name:string,path:string}>
	 */
	protected static function attachment_posts( int $parent_id ): array {
		global $wpdb;
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_parent = %d ORDER BY ID ASC", $parent_id ) );
		$out = array();
		foreach ( $ids as $attachment_id ) {
			$path = get_attached_file( (int) $attachment_id );
			if ( $path ) {
				$out[] = array(
					'name' => wp_basename( $path ),
					'path' => $path,
				);
			}
		}
		return $out;
	}
}
