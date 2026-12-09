<?php
/**
 * Reads tickets of Awesome Support (works while Awesome Support is inactive: the data is read
 * from the posts tables, not through its API).
 *
 * Awesome Support stores a ticket as post type `ticket` (title = subject, content = first message,
 * author = customer account), replies as `ticket_reply` (post_parent = ticket), files as
 * attachments of the ticket or reply, open/closed in the meta `_wpas_status`, the progress in the
 * post status (`queued`, `processing`, `hold`), the agent in `_wpas_assignee` and the priority in
 * the taxonomy `ticket_priority`.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

use SupportCaptain\Tickets\TicketStatus;

final class AwesomeSupportSource {

	public const ID = 'awesome_support';

	public function __construct( private TicketImporter $importer ) {}

	public function label(): string {
		return 'Awesome Support';
	}

	public function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'ticket' AND post_status NOT IN ('trash','auto-draft')" );
	}

	/**
	 * Imports the next tickets after an ID.
	 *
	 * @return array{last_id:int,done:bool,imported:int,skipped:int,failed:int,files_skipped:int}
	 */
	public function run_batch( int $after_id, int $limit ): array {
		global $wpdb;
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'ticket' AND post_status NOT IN ('trash','auto-draft') AND ID > %d ORDER BY ID ASC LIMIT %d", $after_id, $limit ) ) );
		$result = array(
			'last_id'       => $after_id,
			'done'          => count( $ids ) < $limit,
			'imported'      => 0,
			'skipped'       => 0,
			'failed'        => 0,
			'files_skipped' => 0,
		);
		foreach ( $ids as $id ) {
			$data = $this->read( $id );
			$res  = null !== $data ? $this->importer->import( $data ) : array(
				'status'        => 'failed',
				'files_skipped' => 0,
			);
			++$result[ $res['status'] ];
			$result['files_skipped'] += (int) $res['files_skipped'];
			$result['last_id']        = $id;
		}
		return $result;
	}

	/** @return array<string,mixed>|null Input for TicketImporter::import(). */
	public function read( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'ticket' !== $post->post_type ) {
			return null;
		}
		$customer = get_userdata( (int) $post->post_author );
		$closed   = 'closed' === get_post_meta( $id, '_wpas_status', true );
		$status   = $closed ? TicketStatus::CLOSED : ( in_array( $post->post_status, array( 'processing', 'hold' ), true ) ? TicketStatus::IN_PROGRESS : TicketStatus::OPEN );
		$assignee = (int) get_post_meta( $id, '_wpas_assignee', true );

		$messages = array(
			array(
				'author_type' => 'customer',
				'author_id'   => $customer ? (int) $customer->ID : null,
				'author_name' => $customer ? (string) $customer->display_name : '',
				'body'        => TicketImporter::html_to_text( (string) $post->post_content ),
				'created_gmt' => $this->gmt( $post ),
				'files'       => $this->files( $id ),
			),
		);
		foreach ( $this->replies( $id ) as $reply ) {
			$author     = get_userdata( (int) $reply->post_author );
			$messages[] = array(
				'author_type' => (int) $reply->post_author === (int) $post->post_author ? 'customer' : 'agent',
				'author_id'   => $author ? (int) $author->ID : null,
				'author_name' => $author ? (string) $author->display_name : '',
				'body'        => TicketImporter::html_to_text( (string) $reply->post_content ),
				'created_gmt' => $this->gmt( $reply ),
				'files'       => $this->files( (int) $reply->ID ),
			);
		}
		$last = end( $messages );

		return array(
			'source_ref'       => 'awesome_support:' . $id,
			'source'           => 'import',
			'subject'          => (string) $post->post_title,
			'status'           => $status,
			'priority'         => $this->priority( $id ),
			'customer_user_id' => $customer ? (int) $customer->ID : null,
			'customer_email'   => $customer ? (string) $customer->user_email : '',
			'customer_name'    => $customer ? (string) $customer->display_name : '',
			'assignee_id'      => $assignee && get_userdata( $assignee ) ? $assignee : null,
			'created_gmt'      => $this->gmt( $post ),
			'closed_gmt'       => $closed ? (string) $last['created_gmt'] : null,
			'messages'         => $messages,
		);
	}

	/** @return \WP_Post[] */
	private function replies( int $ticket_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE post_type = 'ticket_reply' AND post_parent = %d AND post_status NOT IN ('trash','auto-draft') ORDER BY post_date_gmt ASC, ID ASC", $ticket_id ) );
		return array_map( static fn( object $row ): \WP_Post => new \WP_Post( $row ), (array) $rows );
	}

	/** @return array<int,array{name:string,path:string}> */
	private function files( int $parent_id ): array {
		global $wpdb;
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_parent = %d ORDER BY ID ASC", $parent_id ) );
		$out = array();
		foreach ( $ids as $attachment_id ) {
			$path = get_attached_file( (int) $attachment_id );
			if ( $path && is_readable( $path ) ) {
				$out[] = array(
					'name' => wp_basename( $path ),
					'path' => $path,
				);
			}
		}
		return $out;
	}

	/** Maps the priority term (slug or name) to low / normal / high. */
	private function priority( int $ticket_id ): string {
		global $wpdb;
		$term = $wpdb->get_row( $wpdb->prepare( "SELECT t.slug, t.name FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id WHERE tt.taxonomy = 'ticket_priority' AND tr.object_id = %d LIMIT 1", $ticket_id ) );
		if ( ! $term ) {
			return 'normal';
		}
		$text = strtolower( $term->slug . ' ' . $term->name );
		if ( preg_match( '/high|urgent|critical|hoch|dringend|kritisch/', $text ) ) {
			return 'high';
		}
		if ( preg_match( '/low|niedrig|gering/', $text ) ) {
			return 'low';
		}
		return 'normal';
	}

	private function gmt( \WP_Post $post ): string {
		return '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : get_gmt_from_date( $post->post_date );
	}
}
