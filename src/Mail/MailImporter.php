<?php
/**
 * Turns one incoming e-mail into a ticket or a reply, through TicketService (same validation,
 * events and notifications as the portal).
 *
 * Matching: our Message-ID in In-Reply-To/References, else the ticket number in the subject
 * (as the Notifier writes it, also with a custom format of `support_captain_ticket_number_v1`).
 * The sender must be the customer of the ticket; agents (users with the right to handle tickets)
 * may answer by mail only when the mail answers one of ours (signed Message-ID). Everything else
 * becomes a new ticket with source `email`.
 *
 * Protection: auto replies and bounces are ignored, mails from our own addresses too (loops), the
 * Message-ID makes every mail count once, and a sender may send only so many mails per hour.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

use SupportCaptain\Database\MetaTable;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\Notifier;
use SupportCaptain\Tickets\TicketService;

final class MailImporter {

	/** Ticket meta key with the SHA-1 of every imported Message-ID (idempotency). */
	public const META_MESSAGE_ID = 'mail_message_id';

	/** Ticket meta key with the ID of the mailbox a ticket came in through. */
	public const META_MAILBOX = 'mail_mailbox';

	public function __construct(
		private TicketService $tickets,
		private Attachments $attachments
	) {}

	/**
	 * Imports one raw message.
	 *
	 * @param array<string,mixed> $mailbox Mailbox config (id, address).
	 * @return array{result:string,reason:string,ticket_id:int}
	 *         result: created | replied | duplicate | skipped | failed (retry later)
	 */
	public function import( string $raw, array $mailbox ): array {
		$mail = MimeParser::parse( $raw );
		$hash = sha1( strtolower( $this->message_id( $mail ) ) );

		$reason = $this->skip_reason( $mail, $mailbox );
		/**
		 * Decides whether an incoming mail is ignored ('' = import it).
		 *
		 * @param string              $reason  Core reason: auto_reply, bounce, bulk, loop, no_sender or ''.
		 * @param array<string,mixed> $mail    Parsed mail (headers, from_email, subject, text, …).
		 * @param string              $mailbox Mailbox ID ('default' in the core).
		 */
		$reason = (string) apply_filters( 'support_captain_mail_skip_v1', $reason, $mail, (string) ( $mailbox['id'] ?? 'default' ) );
		if ( '' !== $reason ) {
			return self::result( 'skipped', $reason );
		}

		$known = $this->ticket_by_message( $hash );
		if ( $known ) {
			return self::result( 'duplicate', '', $known );
		}

		if ( ! $this->rate_ok( $mail['from_email'] ) ) {
			return self::result( 'skipped', 'rate_limited' );
		}

		$files = $this->temp_files( $mail['attachments'] );
		try {
			return $this->store( $mail, $hash, $files, (string) ( $mailbox['id'] ?? 'default' ) );
		} finally {
			foreach ( $files as $file ) {
				wp_delete_file( $file['path'] );
			}
		}
	}

	/**
	 * @param array<string,mixed>                          $mail
	 * @param array<int,array{name:string,path:string}>    $files
	 * @param string                                       $mailbox_id ID of the mailbox the mail came from.
	 * @return array{result:string,reason:string,ticket_id:int}
	 */
	private function store( array $mail, string $hash, array $files, string $mailbox_id ): array {
		[ $ticket, $author_type, $author_id ] = $this->match( $mail );

		if ( null !== $ticket ) {
			$body  = QuoteStripper::strip( (string) $mail['text'] );
			$valid = $this->valid_files( $files, 'customer' === $author_type && ! $author_id );
			if ( '' === $body && array() === $valid ) {
				return self::result( 'skipped', 'empty', (int) $ticket['id'] );
			}
			if ( '' === $body ) {
				$body = __( '(attachment only)', 'support-captain' );
			}
			$message = $this->tickets->reply( (int) $ticket['id'], $body, $author_type, $author_id, false, $valid );
			if ( ! is_wp_error( $message ) ) {
				add_metadata( MetaTable::META_TYPE, (int) $ticket['id'], self::META_MESSAGE_ID, $hash );
				return self::result( 'replied', $author_type, (int) $ticket['id'] );
			}
			if ( 'ticket_closed' !== $message->get_error_code() ) {
				return self::result( 'failed', $message->get_error_code(), (int) $ticket['id'] );
			}
			// Closed and reopening is off: the mail starts a new ticket.
		}

		$user    = get_user_by( 'email', (string) $mail['from_email'] );
		$body    = QuoteStripper::clean( (string) $mail['text'] );
		$valid   = $this->valid_files( $files, ! $user );
		$subject = '' !== $mail['subject'] ? (string) $mail['subject'] : __( '(no subject)', 'support-captain' );
		if ( '' === $body ) {
			$body = array() !== $valid ? __( '(attachment only)', 'support-captain' ) : __( '(no text)', 'support-captain' );
		}
		$created = $this->tickets->create(
			array(
				'subject'    => $subject,
				'message'    => $body,
				'email'      => (string) $mail['from_email'],
				'name'       => (string) $mail['from_name'],
				'user_id'    => $user ? (int) $user->ID : 0,
				'source'     => 'email',
				'source_ref' => 'mail:' . $hash,
				'mailbox'    => $mailbox_id, // Seen by the routing filter of add-ons.
				'files'      => $valid,
				'meta'       => array(
					self::META_MESSAGE_ID => $hash,
					self::META_MAILBOX    => $mailbox_id,
				),
			)
		);
		if ( is_wp_error( $created ) ) {
			return self::result( 'invalid_email' === $created->get_error_code() ? 'skipped' : 'failed', $created->get_error_code() );
		}
		return self::result( $created['created'] ? 'created' : 'duplicate', '', (int) $created['ticket']['id'] );
	}

	/**
	 * Ticket and author for a reply, or [null, '', null] for a new ticket.
	 *
	 * @param array<string,mixed> $mail
	 * @return array{0:?array<string,mixed>,1:string,2:?int}
	 */
	private function match( array $mail ): array {
		$ticket_id = 0;
		$signed    = false;
		foreach ( array_merge( (array) $mail['in_reply_to'], array_reverse( (array) $mail['references'] ) ) as $id ) {
			$ticket_id = MessageIds::ticket_id( (string) $id );
			if ( $ticket_id ) {
				$signed = true;
				break;
			}
		}
		if ( ! $ticket_id ) {
			$ticket_id = self::ticket_from_subject( (string) $mail['subject'] );
		}
		/**
		 * Ticket an incoming mail answers (0: new ticket). For number formats the core cannot find.
		 * The sender check still follows.
		 *
		 * @param int                 $ticket_id Found ticket ID or 0.
		 * @param array<string,mixed> $mail      Parsed mail.
		 */
		$ticket_id = (int) apply_filters( 'support_captain_mail_ticket_id_v1', $ticket_id, $mail );
		$ticket    = $ticket_id > 0 ? $this->tickets->get( $ticket_id ) : null;
		if ( null === $ticket ) {
			return array( null, '', null );
		}

		$from     = strtolower( (string) $mail['from_email'] );
		$customer = ! empty( $ticket['customer_user_id'] ) ? get_userdata( (int) $ticket['customer_user_id'] ) : false;
		if ( strtolower( (string) $ticket['customer_email'] ) === $from || ( $customer && strtolower( (string) $customer->user_email ) === $from ) ) {
			return array( $ticket, 'customer', $customer ? (int) $customer->ID : null );
		}
		$user = get_user_by( 'email', $from );
		if ( $signed && $user && user_can( $user, Capabilities::HANDLE_TICKETS ) ) {
			return array( $ticket, 'agent', (int) $user->ID );
		}
		return array( null, '', null );
	}

	/**
	 * Ticket ID from a subject: every number in it is tried, and it counts only when the display
	 * number of that ticket (`#12`, or `SC-2026-0012` with a custom format) appears in the subject.
	 */
	public static function ticket_from_subject( string $subject ): int {
		if ( ! preg_match_all( '/\d{1,19}/', $subject, $m ) ) {
			return 0;
		}
		$tried = array();
		foreach ( array_slice( $m[0], 0, 10 ) as $digits ) {
			$id = (int) ltrim( $digits, '0' );
			if ( $id < 1 || isset( $tried[ $id ] ) ) {
				continue;
			}
			$tried[ $id ] = true;
			$number       = TicketService::number( $id );
			if ( '' !== $number && preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $number, '/' ) . '(?![\p{N}])/u', $subject ) ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * @param array<string,mixed> $mail
	 * @param array<string,mixed> $mailbox
	 */
	private function skip_reason( array $mail, array $mailbox ): string {
		$from = (string) $mail['from_email'];
		if ( ! is_email( $from ) ) {
			return 'no_sender';
		}
		$auto = strtolower( MimeParser::header( $mail, 'auto-submitted' ) );
		if ( ( '' !== $auto && 'no' !== $auto ) || '' !== MimeParser::header( $mail, 'x-autoreply' ) || '' !== MimeParser::header( $mail, 'x-autorespond' ) || '' !== MimeParser::header( $mail, 'x-autoresponder' ) ) {
			return 'auto_reply';
		}
		$local = strtolower( (string) strstr( $from, '@', true ) );
		if ( in_array( $local, array( 'mailer-daemon', 'postmaster', 'mail-daemon', 'mailerdaemon' ), true )
			|| '<>' === str_replace( ' ', '', MimeParser::header( $mail, 'return-path' ) )
			|| 'multipart/report' === $mail['content_type'] ) {
			return 'bounce';
		}
		if ( in_array( strtolower( trim( MimeParser::header( $mail, 'precedence' ) ) ), array( 'bulk', 'junk', 'list', 'auto_reply' ), true ) ) {
			return 'bulk';
		}
		$own  = array_filter( array( strtolower( (string) ( $mailbox['address'] ?? '' ) ), strtolower( Notifier::from_address() ) ) );
		$loop = strtolower( MimeParser::header( $mail, 'x-loop' ) );
		if ( in_array( $from, $own, true ) || ( '' !== $loop && array() !== array_filter( $own, static fn( string $a ): bool => str_contains( $loop, $a ) ) ) ) {
			return 'loop';
		}
		return '';
	}

	/** @param array<string,mixed> $mail */
	private function message_id( array $mail ): string {
		if ( '' !== $mail['message_id'] ) {
			return (string) $mail['message_id'];
		}
		// Without a Message-ID: date, sender, subject and text identify the mail.
		return 'no-id:' . sha1( MimeParser::header( $mail, 'date' ) . '|' . $mail['from_email'] . '|' . $mail['subject'] . '|' . mb_substr( (string) $mail['text'], 0, 500 ) );
	}

	private function ticket_by_message( string $hash ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT sc_ticket_id FROM {$wpdb->sc_ticketmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				self::META_MESSAGE_ID,
				$hash
			)
		);
	}

	/** Mails per sender and hour (setting mail_in_rate_limit); counts the mail. */
	private function rate_ok( string $email ): bool {
		$key   = 'support_captain_mrl_' . substr( hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'nonce' ) ), 0, 32 );
		$count = (int) get_transient( $key );
		if ( $count >= Settings::int( 'mail_in_rate_limit' ) ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Writes attachments into temporary files for Attachments::validate() (`path` entries).
	 *
	 * @param array<int,array{name:string,mime:string,content:string}> $attachments
	 * @return array<int,array{name:string,path:string}>
	 */
	private function temp_files( array $attachments ): array {
		if ( array() === $attachments || ! $this->attachments->enabled() ) {
			return array();
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$out = array();
		foreach ( array_slice( $attachments, 0, 20 ) as $attachment ) {
			if ( '' === $attachment['content'] ) {
				continue;
			}
			$path = wp_tempnam( 'sc-mail' );
			if ( '' === $path || false === file_put_contents( $path, $attachment['content'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temp file for validation.
				continue;
			}
			$out[] = array(
				'name' => $attachment['name'],
				'path' => $path,
			);
		}
		return $out;
	}

	/**
	 * Same rules as the portal, but one bad file does not reject the whole mail: files that fail
	 * are left out, and at most the allowed number is taken.
	 *
	 * @param array<int,array{name:string,path:string}> $files
	 * @return array<int,array{name:string,path:string}> Files that pass, as input for TicketService.
	 */
	private function valid_files( array $files, bool $guest ): array {
		$valid = array();
		foreach ( $files as $file ) {
			if ( count( $valid ) >= $this->attachments->max_files() ) {
				break;
			}
			$checked = $this->attachments->validate( array( $file ), $guest );
			if ( is_array( $checked ) && isset( $checked[0] ) ) {
				$valid[] = $file;
			}
		}
		return $valid;
	}

	/** @return array{result:string,reason:string,ticket_id:int} */
	private static function result( string $result, string $reason = '', int $ticket_id = 0 ): array {
		return array(
			'result'    => $result,
			'reason'    => $reason,
			'ticket_id' => $ticket_id,
		);
	}
}
