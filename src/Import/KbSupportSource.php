<?php
/**
 * Reads tickets of KB Support from the posts tables and its customer table (works while KB Support
 * is inactive).
 *
 * Checked against the KB Support source (version 1.7.4, includes/post-types.php, includes/tickets,
 * includes/customers, includes/files.php):
 * - Ticket: post type `kbs_ticket`, title = subject, content = first message (HTML), post status
 *   `new`, `open` (agent assigned or re-opened), `hold` or `closed`; closing date in the meta
 *   `_kbs_ticket_closed_date` (site-local time).
 * - Customer: meta `_kbs_ticket_customer_id` (→ table `kbs_customers` with `user_id`, `email`,
 *   `name`), `_kbs_ticket_user_email`, `_kbs_ticket_user_id`, name also in `_ticket_data` →
 *   `user_info`.
 * - Agent: meta `_kbs_ticket_agent_id` (WordPress user). KB Support has no priority.
 * - Replies: post type `kbs_ticket_reply` (post_parent = ticket); agent replies carry the meta
 *   `_kbs_reply_agent_id`, customer replies `_kbs_reply_customer_id`, participants
 *   `_kbs_reply_participant` (e-mail).
 * - Internal notes: comments of the ticket with comment_type `kbs_ticket_note` (user_id 0 = notes
 *   written by KB Support itself).
 * - Files: attachments of the ticket or reply (post_parent).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

use SupportCaptain\Tickets\TicketStatus;

final class KbSupportSource extends TicketSource {

	public const ID = 'kb_support';

	private const SKIP_STATUSES = "('trash','auto-draft','draft','inherit')";

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'KB Support';
	}

	public function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'kbs_ticket' AND post_status NOT IN " . self::SKIP_STATUSES ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant.
	}

	/** @return int[] */
	protected function ids_after( int $after_id, int $limit ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'kbs_ticket' AND post_status NOT IN " . self::SKIP_STATUSES . ' AND ID > %d ORDER BY ID ASC LIMIT %d', $after_id, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant.
	}

	/** @return array<string,mixed>|null */
	public function read( int $id ): ?array {
		global $wpdb;
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'kbs_ticket' !== $post->post_type ) {
			return null;
		}
		$customer = $this->customer( $id );
		$created  = $this->gmt( $post );

		$messages = array(
			array(
				'author_type' => 'customer',
				'author_id'   => $customer['user_id'],
				'author_name' => $customer['name'],
				'body'        => TicketImporter::html_to_text( (string) $post->post_content ),
				'created_gmt' => $created,
				'files'       => self::attachment_posts( $id ),
			),
		);

		$replies = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE post_type = 'kbs_ticket_reply' AND post_parent = %d AND post_status NOT IN ('trash','auto-draft') ORDER BY post_date_gmt ASC, ID ASC", $id ) );
		foreach ( $replies as $row ) {
			$reply    = new \WP_Post( $row );
			$agent_id = (int) get_post_meta( $reply->ID, '_kbs_reply_agent_id', true );
			if ( $agent_id ) {
				$user      = get_userdata( $agent_id );
				$author_id = $user ? $agent_id : null;
				$name      = $user ? (string) $user->display_name : '';
				$is_agent  = true;
			} else {
				$author    = $this->reply_customer( $reply, $customer );
				$author_id = $author['user_id'];
				$name      = $author['name'];
				$is_agent  = false;
			}
			$messages[] = array(
				'author_type' => $is_agent ? 'agent' : 'customer',
				'author_id'   => $author_id,
				'author_name' => $name,
				'body'        => TicketImporter::html_to_text( (string) $reply->post_content ),
				'created_gmt' => $this->gmt( $reply ),
				'files'       => self::attachment_posts( (int) $reply->ID ),
			);
		}

		$notes = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = 'kbs_ticket_note' ORDER BY comment_date_gmt ASC, comment_ID ASC", $id ) );
		foreach ( $notes as $note ) {
			$user       = (int) $note->user_id ? get_userdata( (int) $note->user_id ) : false;
			$messages[] = array(
				'author_type' => $user ? 'agent' : 'system',
				'author_id'   => $user ? (int) $user->ID : null,
				'author_name' => $user ? (string) $user->display_name : 'KB Support',
				'body'        => TicketImporter::html_to_text( (string) $note->comment_content ),
				'created_gmt' => self::valid_date( $note->comment_date_gmt ) ? (string) $note->comment_date_gmt : self::local_to_gmt( $note->comment_date ),
				'internal'    => true,
			);
		}
		usort( $messages, static fn( array $a, array $b ): int => strcmp( (string) $a['created_gmt'], (string) $b['created_gmt'] ) );

		// KB Support has no "waiting for the customer" status: an open ticket whose last public
		// message came from an agent is in progress, as in Support Captain.
		$public = array_values( array_filter( $messages, static fn( array $m ): bool => empty( $m['internal'] ) ) );
		$last   = end( $public );
		$status = match ( $post->post_status ) {
			'closed' => TicketStatus::CLOSED,
			'hold'   => TicketStatus::IN_PROGRESS,
			default  => $last && 'agent' === $last['author_type'] ? TicketStatus::IN_PROGRESS : TicketStatus::OPEN,
		};
		$closed   = self::local_to_gmt( (string) get_post_meta( $id, '_kbs_ticket_closed_date', true ) );
		$agent_id = (int) get_post_meta( $id, '_kbs_ticket_agent_id', true );
		$agent    = $agent_id ? get_userdata( $agent_id ) : false;

		return array(
			'source_ref'       => self::ID . ':' . $id,
			'source'           => 'import',
			'subject'          => (string) $post->post_title,
			'status'           => $status,
			'priority'         => 'normal',
			'customer_user_id' => $customer['user_id'],
			'customer_email'   => $customer['email'],
			'customer_name'    => $customer['name'],
			'assignee_id'      => $agent ? $agent_id : null,
			'created_gmt'      => $created,
			'closed_gmt'       => '' !== $closed ? $closed : ( 'closed' === $post->post_status ? $this->modified_gmt( $post ) : null ),
			'meta'             => array(
				'import_status' => (string) $post->post_status,
				'import_agent'  => $agent ? trim( $agent->display_name . ' (' . $agent->user_email . ')' ) : '',
			),
			'messages'         => $messages,
		);
	}

	/** @return array{name:string,email:string,user_id:int|null} */
	private function customer( int $ticket_id ): array {
		$row   = $this->customer_row( (int) get_post_meta( $ticket_id, '_kbs_ticket_customer_id', true ) );
		$email = (string) get_post_meta( $ticket_id, '_kbs_ticket_user_email', true );
		$user  = (int) get_post_meta( $ticket_id, '_kbs_ticket_user_id', true );
		$data  = get_post_meta( $ticket_id, '_ticket_data', true );
		$info  = is_array( $data ) && isset( $data['user_info'] ) ? maybe_unserialize( $data['user_info'] ) : array();
		$info  = is_array( $info ) ? $info : array();
		$name  = $row ? (string) $row->name : trim( ( $info['first_name'] ?? '' ) . ' ' . ( $info['last_name'] ?? '' ) );
		if ( $row && ! $user ) {
			$user = (int) $row->user_id;
		}
		return array(
			'name'    => $name,
			'email'   => '' !== $email ? $email : ( $row ? (string) $row->email : (string) ( $info['email'] ?? '' ) ),
			'user_id' => $user && get_userdata( $user ) ? $user : null,
		);
	}

	/**
	 * Author of a customer reply: the customer record of the reply, the participant e-mail or the
	 * ticket customer.
	 *
	 * @param array{name:string,email:string,user_id:int|null} $ticket_customer
	 * @return array{name:string,user_id:int|null}
	 */
	private function reply_customer( \WP_Post $reply, array $ticket_customer ): array {
		global $wpdb;
		$row = $this->customer_row( (int) get_post_meta( $reply->ID, '_kbs_reply_customer_id', true ) );
		if ( ! $row ) {
			$email = (string) get_post_meta( $reply->ID, '_kbs_reply_participant', true );
			if ( '' !== $email && self::customer_table_exists() ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kbs_customers WHERE email = %s", $email ) );
				if ( ! $row ) {
					return array(
						'name'    => $email,
						'user_id' => null,
					);
				}
			}
		}
		if ( ! $row ) {
			$user = (int) $reply->post_author ? get_userdata( (int) $reply->post_author ) : false;
			return $user ? array(
				'name'    => (string) $user->display_name,
				'user_id' => (int) $user->ID,
			) : array(
				'name'    => $ticket_customer['name'],
				'user_id' => $ticket_customer['user_id'],
			);
		}
		$user_id = (int) $row->user_id;
		return array(
			'name'    => (string) $row->name,
			'user_id' => $user_id && get_userdata( $user_id ) ? $user_id : null,
		);
	}

	private function customer_row( int $customer_id ): ?object {
		global $wpdb;
		if ( ! $customer_id || ! self::customer_table_exists() ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}kbs_customers WHERE id = %d", $customer_id ) );
		return $row ? $row : null;
	}

	private static function customer_table_exists(): bool {
		return self::table_exists( 'kbs_customers' );
	}

	private function gmt( \WP_Post $post ): string {
		return self::valid_date( $post->post_date_gmt ) ? $post->post_date_gmt : get_gmt_from_date( $post->post_date );
	}

	private function modified_gmt( \WP_Post $post ): string {
		return self::valid_date( $post->post_modified_gmt ) ? $post->post_modified_gmt : get_gmt_from_date( $post->post_modified );
	}
}
