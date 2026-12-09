<?php
/**
 * Writes imported tickets: original dates, statuses and authors, no events and no e-mails (an
 * import must not notify customers or trigger workflows). Idempotent through source_ref.
 *
 * Sources (Import\Sources\*) only read their data and hand over plain arrays.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\MessageRepository;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class TicketImporter {

	public function __construct(
		private TicketRepository $tickets,
		private MessageRepository $messages,
		private Attachments $attachments
	) {}

	/**
	 * Imports one ticket.
	 *
	 * @param array{
	 *     source_ref:string, subject:string, status:string, priority?:string,
	 *     customer_user_id?:int|null, customer_email:string, customer_name?:string, assignee_id?:int|null,
	 *     created_gmt:string, closed_gmt?:string|null, source?:string,
	 *     messages:array<int,array{author_type:string,author_id?:int|null,author_name?:string,body:string,created_gmt:string,files?:array<int,array{name:string,path:string}>}>
	 * } $data
	 * @return array{status:'imported'|'skipped'|'failed',ticket_id:int,files_skipped:int,error?:string}
	 */
	public function import( array $data ): array {
		$ref = substr( sanitize_text_field( $data['source_ref'] ), 0, 190 );
		if ( '' === $ref ) {
			return array(
				'status'        => 'failed',
				'ticket_id'     => 0,
				'files_skipped' => 0,
				'error'         => 'missing source_ref',
			);
		}
		$existing = $this->tickets->find_by_source_ref( $ref );
		if ( $existing ) {
			return array(
				'status'        => 'skipped',
				'ticket_id'     => (int) $existing['id'],
				'files_skipped' => 0,
			);
		}
		$messages = array_values( array_filter( $data['messages'], static fn( array $m ): bool => '' !== trim( (string) $m['body'] ) || ! empty( $m['files'] ) ) );
		if ( array() === $messages ) {
			$messages = array(
				array(
					'author_type' => 'customer',
					'body'        => '–',
					'created_gmt' => $data['created_gmt'],
				),
			);
		}
		$status   = TicketStatus::exists( $data['status'] ) ? $data['status'] : TicketStatus::OPEN;
		$priority = isset( $data['priority'] ) && array_key_exists( $data['priority'], TicketStatus::priorities() ) ? $data['priority'] : 'normal';
		$last     = end( $messages );
		$email    = sanitize_email( $data['customer_email'] );

		$id = $this->tickets->insert(
			array(
				'subject'          => mb_substr( trim( sanitize_text_field( $data['subject'] ) ), 0, TicketService::MAX_SUBJECT ) ?: '–',
				'status'           => $status,
				'priority'         => $priority,
				'department'       => null,
				'customer_user_id' => ! empty( $data['customer_user_id'] ) ? (int) $data['customer_user_id'] : null,
				'customer_email'   => '' !== $email ? $email : 'unknown@invalid.invalid',
				'customer_name'    => mb_substr( sanitize_text_field( (string) ( $data['customer_name'] ?? '' ) ), 0, 190 ),
				'assignee_id'      => ! empty( $data['assignee_id'] ) ? (int) $data['assignee_id'] : null,
				'access_nonce'     => TicketService::new_nonce(),
				'source'           => sanitize_key( (string) ( $data['source'] ?? 'import' ) ) ?: 'import',
				'source_ref'       => $ref,
				'last_reply_by'    => (string) $last['author_type'],
				'created_gmt'      => $data['created_gmt'],
				'updated_gmt'      => (string) $last['created_gmt'],
				'last_reply_gmt'   => (string) $last['created_gmt'],
				'closed_gmt'       => TicketStatus::is_closed( $status ) ? ( $data['closed_gmt'] ?? (string) $last['created_gmt'] ) : null,
			)
		);
		if ( ! $id ) {
			return array(
				'status'        => 'failed',
				'ticket_id'     => 0,
				'files_skipped' => 0,
				'error'         => 'insert failed',
			);
		}

		$skipped = 0;
		foreach ( $messages as $message ) {
			$type       = in_array( $message['author_type'], array( 'customer', 'agent', 'system' ), true ) ? $message['author_type'] : 'system';
			$message_id = $this->messages->insert(
				array(
					'ticket_id'   => $id,
					'author_type' => $type,
					'author_id'   => ! empty( $message['author_id'] ) ? (int) $message['author_id'] : null,
					'author_name' => mb_substr( sanitize_text_field( (string) ( $message['author_name'] ?? '' ) ), 0, 190 ),
					'body'        => mb_substr( trim( sanitize_textarea_field( (string) $message['body'] ) ), 0, TicketService::MAX_BODY ),
					'created_gmt' => (string) $message['created_gmt'],
				)
			);
			foreach ( (array) ( $message['files'] ?? array() ) as $file ) {
				// One by one: a file the current settings reject is skipped, not the ticket.
				$valid = $this->attachments->validate( array( $file ), false );
				if ( $message_id && is_array( $valid ) && array() !== $this->attachments->store( $id, $message_id, $valid ) ) {
					continue;
				}
				++$skipped;
			}
		}

		return array(
			'status'        => 'imported',
			'ticket_id'     => $id,
			'files_skipped' => $skipped,
		);
	}

	/** Plain text from the HTML of other help desks (paragraphs and line breaks kept). */
	public static function html_to_text( string $html ): string {
		$html = preg_replace( '#<br\s*/?>#i', "\n", $html ) ?? $html;
		$html = preg_replace( '#</(p|div|li|h[1-6]|blockquote|pre|tr)>#i', "\n\n", $html ) ?? $html;
		$text = str_replace( "\u{00A0}", ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', $text ) ) );
	}
}
