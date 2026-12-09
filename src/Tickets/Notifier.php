<?php
/**
 * Basic e-mail notifications (free): new ticket and new reply, to the team and the customer.
 *
 * Plain text mails through wp_mail(). Every mail passes the filter `support_captain_mail_v1`
 * (Pro: HTML layout, reply-by-mail address for e-mail piping); returning an empty `to` cancels it.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;

final class Notifier {

	public function __construct( private TicketService $service ) {}

	public function register( Plugin $plugin ): void {
		add_action( 'support_captain_ticket_created_v1', array( $this, 'ticket_created' ), 10, 2 );
		add_action( 'support_captain_reply_added_v1', array( $this, 'reply_added' ), 10, 2 );
	}

	/**
	 * @param array<string,mixed> $ticket
	 * @param array<string,mixed> $context
	 */
	public function ticket_created( array $ticket, array $context ): void {
		$message = (string) ( $context['message'] ?? '' );
		if ( Settings::bool( 'notify_admin_new' ) ) {
			$this->send(
				'admin_new',
				$this->team_recipients(),
				/* translators: 1: ticket number, 2: subject */
				sprintf( __( '[New ticket %1$s] %2$s', 'support-captain' ), $ticket['number'], $ticket['subject'] ),
				implode(
					"\n\n",
					array(
						/* translators: 1: customer name, 2: customer e-mail */
						sprintf( __( 'From: %1$s <%2$s>', 'support-captain' ), $ticket['customer_name'], $ticket['customer_email'] ),
						/* translators: %s: priority */
						sprintf( __( 'Priority: %s', 'support-captain' ), TicketStatus::priority_label( (string) $ticket['priority'] ) ),
						$message,
						/* translators: %s: URL */
						sprintf( __( 'Answer in the admin: %s', 'support-captain' ), self::admin_url( (int) $ticket['id'] ) ),
					)
				),
				$ticket
			);
		}
		if ( Settings::bool( 'notify_customer_new' ) ) {
			$url   = (string) ( $context['access_url'] ?? '' );
			$lines = array(
				$this->greeting( (string) $ticket['customer_name'] ),
				/* translators: 1: ticket number, 2: subject */
				sprintf( __( 'we received your request %1$s "%2$s" and will answer as soon as possible.', 'support-captain' ), $ticket['number'], $ticket['subject'] ),
			);
			if ( '' !== $url ) {
				/* translators: %s: URL */
				$lines[] = sprintf( __( 'You can follow and answer your ticket here: %s', 'support-captain' ), $url );
				$lines[] = __( 'Please keep this link private: everyone who has it can read the ticket.', 'support-captain' );
			}
			$lines[] = $this->signature();
			$this->send(
				'customer_new',
				array( (string) $ticket['customer_email'] ),
				/* translators: 1: ticket number, 2: subject */
				sprintf( __( 'Your request %1$s: %2$s', 'support-captain' ), $ticket['number'], $ticket['subject'] ),
				implode( "\n\n", $lines ),
				$ticket
			);
		}
	}

	/**
	 * @param array<string,mixed> $message
	 * @param array<string,mixed> $ticket
	 */
	public function reply_added( array $message, array $ticket ): void {
		if ( ! empty( $message['is_internal'] ) ) {
			return;
		}
		if ( 'agent' === $message['author_type'] && Settings::bool( 'notify_customer_reply' ) ) {
			// Logged-in customers get the plain link (login required), guests the magic link.
			$url   = $this->service->access_url( (int) $ticket['id'], empty( $ticket['customer_user_id'] ) );
			$lines = array(
				$this->greeting( (string) $ticket['customer_name'] ),
				/* translators: %s: ticket number */
				sprintf( __( 'there is a new answer to your ticket %s:', 'support-captain' ), $ticket['number'] ),
				(string) $message['body'],
			);
			if ( '' !== $url ) {
				/* translators: %s: URL */
				$lines[] = sprintf( __( 'View the conversation: %s', 'support-captain' ), $url );
			}
			$lines[] = $this->signature();
			$this->send(
				'customer_reply',
				array( (string) $ticket['customer_email'] ),
				/* translators: 1: ticket number, 2: subject */
				sprintf( __( 'Re: %2$s [%1$s]', 'support-captain' ), $ticket['number'], $ticket['subject'] ),
				implode( "\n\n", $lines ),
				$ticket
			);
		} elseif ( 'customer' === $message['author_type'] && Settings::bool( 'notify_admin_reply' ) ) {
			$to = $this->team_recipients();
			if ( ! empty( $ticket['assignee_id'] ) ) {
				$user = get_userdata( (int) $ticket['assignee_id'] );
				if ( $user ) {
					$to = array( (string) $user->user_email );
				}
			}
			$this->send(
				'admin_reply',
				$to,
				/* translators: 1: ticket number, 2: subject */
				sprintf( __( '[Reply %1$s] %2$s', 'support-captain' ), $ticket['number'], $ticket['subject'] ),
				implode(
					"\n\n",
					array(
						/* translators: %s: customer name */
						sprintf( __( '%s answered:', 'support-captain' ), '' !== $ticket['customer_name'] ? $ticket['customer_name'] : $ticket['customer_email'] ),
						(string) $message['body'],
						/* translators: %s: URL */
						sprintf( __( 'Answer in the admin: %s', 'support-captain' ), self::admin_url( (int) $ticket['id'] ) ),
					)
				),
				$ticket
			);
		}
	}

	/** @return string[] */
	private function team_recipients(): array {
		$setting = Settings::string( 'notify_email' );
		$list    = '' !== $setting ? array_map( 'trim', explode( ',', $setting ) ) : array( (string) get_option( 'admin_email' ) );
		return array_values( array_filter( $list, 'is_email' ) );
	}

	private function signature(): string {
		$name = Settings::string( 'mail_from_name' );
		return '— ' . ( '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	public static function admin_url( int $ticket_id ): string {
		return admin_url( 'admin.php?page=support-captain-tickets&ticket=' . $ticket_id );
	}

	/**
	 * @param string[]            $to
	 * @param array<string,mixed> $ticket
	 */
	private function send( string $kind, array $to, string $subject, string $body, array $ticket ): void {
		$from_name = Settings::string( 'mail_from_name' );
		$mail      = array(
			'to'          => $to,
			'subject'     => $subject,
			'body'        => $body,
			'headers'     => array(),
			'attachments' => array(),
		);
		if ( '' !== $from_name ) {
			$mail['headers'][] = 'From: ' . str_replace( array( "\r", "\n", '<', '>' ), '', $from_name ) . ' <' . self::from_address() . '>';
		}
		/**
		 * Filters a notification before sending. Empty `to` cancels it.
		 *
		 * @param array{to:string[],subject:string,body:string,headers:string[],attachments:string[]} $mail
		 * @param string              $kind   admin_new | admin_reply | customer_new | customer_reply
		 * @param array<string,mixed> $ticket Ticket DTO.
		 */
		$mail = apply_filters( 'support_captain_mail_v1', $mail, $kind, $ticket );
		if ( ! is_array( $mail ) || empty( $mail['to'] ) ) {
			return;
		}
		$recipients = array_values( array_filter( array_map( 'strval', (array) $mail['to'] ), 'is_email' ) );
		if ( array() === $recipients ) {
			return;
		}
		wp_mail(
			$recipients,
			str_replace( array( "\r", "\n" ), ' ', wp_specialchars_decode( (string) $mail['subject'], ENT_QUOTES ) ),
			(string) $mail['body'],
			(array) ( $mail['headers'] ?? array() ),
			(array) ( $mail['attachments'] ?? array() )
		);
	}

	/** Default sender address of notifications (also used to detect mail loops). */
	public static function from_address(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? preg_replace( '/^www\./', '', $host ) : 'localhost';
		return 'wordpress@' . $host;
	}

	private function greeting( string $name ): string {
		/* translators: %s: customer name */
		return '' !== $name ? sprintf( __( 'Hello %s,', 'support-captain' ), $name ) : __( 'Hello,', 'support-captain' );
	}
}
