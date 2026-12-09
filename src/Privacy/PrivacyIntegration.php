<?php
/**
 * WordPress privacy tools: export and erase the tickets of an e-mail address
 * (Tools → Export/Erase Personal Data), plus a suggested privacy policy text.
 *
 * Erasure anonymizes instead of deleting: the conversation of the team stays for the
 * documentation, customer name, address, customer messages and their attachments are removed.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Privacy;

use SupportCaptain\Plugin;
use SupportCaptain\Support\Clock;
use SupportCaptain\Tickets\MessageRepository;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\TicketService;

final class PrivacyIntegration {

	private const PAGE_SIZE = 20;

	public function __construct(
		private TicketRepository $tickets,
		private MessageRepository $messages,
		private TicketService $service,
		private Attachments $attachments
	) {}

	public function register( Plugin $plugin ): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'admin_init', array( $this, 'policy_text' ) );
	}

	/**
	 * @param array<string,array<string,mixed>> $exporters
	 * @return array<string,array<string,mixed>>
	 */
	public function exporters( array $exporters ): array {
		$exporters['support-captain'] = array(
			'exporter_friendly_name' => __( 'Support Captain tickets', 'support-captain' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string,array<string,mixed>> $erasers
	 * @return array<string,array<string,mixed>>
	 */
	public function erasers( array $erasers ): array {
		$erasers['support-captain'] = array(
			'eraser_friendly_name' => __( 'Support Captain tickets', 'support-captain' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/** @return array{data:array<int,array<string,mixed>>,done:bool} */
	public function export( string $email, int $page = 1 ): array {
		$result = $this->tickets->query(
			array(
				'customer_email' => $email,
				'per_page'       => self::PAGE_SIZE,
				'page'           => $page,
				'orderby'        => 'id',
				'order'          => 'ASC',
			)
		);
		$data   = array();
		foreach ( $result['items'] as $row ) {
			$items = array(
				array(
					'name'  => __( 'Subject', 'support-captain' ),
					'value' => (string) $row['subject'],
				),
				array(
					'name'  => __( 'Status', 'support-captain' ),
					'value' => (string) $row['status'],
				),
				array(
					'name'  => __( 'Name', 'support-captain' ),
					'value' => (string) $row['customer_name'],
				),
				array(
					'name'  => __( 'Created', 'support-captain' ),
					'value' => Clock::display( (string) $row['created_gmt'] ),
				),
			);
			$files = $this->attachments->by_message( (int) $row['id'] );
			foreach ( $this->messages->for_ticket( (int) $row['id'] ) as $i => $message ) {
				$names   = array_map( static fn( array $f ): string => (string) $f['name'], $files[ (int) $message['id'] ] ?? array() );
				$items[] = array(
					/* translators: 1: number of the message, 2: author type */
					'name'  => sprintf( __( 'Message %1$d (%2$s)', 'support-captain' ), $i + 1, $message['author_type'] ),
					'value' => (string) $message['body'] . ( array() !== $names ? "\n" . __( 'Attachments:', 'support-captain' ) . ' ' . implode( ', ', $names ) : '' ),
				);
			}
			$data[] = array(
				'group_id'    => 'support-captain-tickets',
				'group_label' => __( 'Support tickets', 'support-captain' ),
				'item_id'     => 'ticket-' . (int) $row['id'],
				'data'        => $items,
			);
		}
		return array(
			'data' => $data,
			'done' => $page * self::PAGE_SIZE >= $result['total'],
		);
	}

	/** @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool} */
	public function erase( string $email, int $page = 1 ): array {
		// Always page 1: anonymized tickets no longer match the address.
		$result  = $this->tickets->query(
			array(
				'customer_email' => $email,
				'per_page'       => self::PAGE_SIZE,
			)
		);
		$removed = false;
		foreach ( $result['items'] as $row ) {
			$id       = (int) $row['id'];
			$customer = array_filter( $this->messages->for_ticket( $id, true ), static fn( array $m ): bool => 'customer' === $m['author_type'] );
			$this->attachments->delete_for_messages( array_column( $customer, 'id' ) );
			$this->messages->anonymize_ticket( $id, __( '[removed on request]', 'support-captain' ) );
			$this->tickets->update(
				$id,
				array(
					'customer_email'   => 'deleted-' . $id . '@invalid.invalid',
					'customer_name'    => '',
					'customer_user_id' => null,
				)
			);
			$this->service->rotate_key( $id );
			/**
			 * A ticket was anonymized by a privacy erasure request.
			 *
			 * @param int $ticket_id
			 */
			do_action( 'support_captain_ticket_anonymized_v1', $id );
			$removed = true;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $result['total'] <= self::PAGE_SIZE,
		);
	}

	public function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Support Captain', 'support-captain' ),
			wp_kses_post(
				'<p>' . __( 'When you open a support ticket, we store your name, e-mail address, the subject and the messages of the conversation on this website to answer your request. If you have an account, the ticket is linked to it. We send you e-mails about your ticket. You can ask us to export or delete this data.', 'support-captain' ) . '</p>'
			)
		);
	}
}
