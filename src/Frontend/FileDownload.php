<?php
/**
 * Delivers ticket attachments: `/?sc_file=<id>` (+ `sc_key=<magic link key>` for guests).
 *
 * Access follows the ticket: agents, the customer's account or the magic link key. Attachments of
 * internal notes are for agents only. Files are sent with nosniff and a sandbox CSP; only common
 * image types are shown inline, everything else is a download.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Frontend;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\Plugin;
use SupportCaptain\Support\RateLimiter;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\MessageRepository;
use SupportCaptain\Tickets\TicketService;

final class FileDownload {

	public function __construct(
		private Attachments $attachments,
		private TicketService $service,
		private MessageRepository $messages
	) {}

	public function register( Plugin $plugin ): void {
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 0 );
	}

	public function maybe_serve(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only download, authorized below.
		if ( ! isset( $_GET['sc_file'] ) ) {
			return;
		}
		$id  = absint( $_GET['sc_file'] );
		$key = isset( $_GET['sc_key'] ) ? sanitize_text_field( wp_unslash( $_GET['sc_key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== $key && ! is_user_logged_in() && ! RateLimiter::hit( 'file', 120, MINUTE_IN_SECONDS ) ) {
			$this->deny( 429 );
		}
		$row = $id ? $this->attachments->find( $id ) : null;
		if ( ! $row || ! $this->may_download( $row, $key ) ) {
			$this->deny( 404 );
		}
		$path = $this->attachments->path( $row );
		if ( '' === $path ) {
			$this->deny( 404 );
		}
		$this->send( $path, (string) $row['file_name'], (string) $row['mime'], (int) $row['size'] );
	}

	/** @param array<string,mixed> $row */
	public function may_download( array $row, string $key ): bool {
		$ticket_id = (int) $row['ticket_id'];
		$user_id   = get_current_user_id();
		$is_agent  = $user_id && user_can( $user_id, Capabilities::HANDLE_TICKETS );
		$message   = $this->messages->find( (int) $row['message_id'] );
		if ( ! $message || (int) $message['ticket_id'] !== $ticket_id ) {
			return false;
		}
		if ( ! empty( $message['is_internal'] ) && ! $is_agent ) {
			return false;
		}
		return $this->service->user_can_view( $ticket_id, $user_id ) || $this->service->key_matches( $ticket_id, $key );
	}

	private function send( string $path, string $name, string $mime, int $size ): never {
		$inline = $this->attachments->is_inline( $mime );
		$ascii  = preg_replace( '/[^A-Za-z0-9._-]/', '_', $name );
		nocache_headers();
		header( 'Content-Type: ' . ( '' !== $mime ? $mime : 'application/octet-stream' ) );
		header( 'Content-Length: ' . (string) ( $size > 0 ? $size : filesize( $path ) ) );
		header( sprintf( "Content-Disposition: %s; filename=\"%s\"; filename*=UTF-8''%s", $inline ? 'inline' : 'attachment', $ascii, rawurlencode( $name ) ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	private function deny( int $status ): never {
		nocache_headers();
		status_header( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( 429 === $status ? __( 'Too many requests. Please wait a moment.', 'support-captain' ) : __( 'File not found.', 'support-captain' ) );
		exit;
	}
}
