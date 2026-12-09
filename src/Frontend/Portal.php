<?php
/**
 * Customer ticket portal ([support_captain_portal] / block "Ticket portal").
 *
 * Views (query args on the portal page):
 * - default        logged in: own tickets; guest: new ticket form
 * - sc_view=new    new ticket form
 * - sc_view=lookup guests ask for their ticket links by e-mail
 * - sc_ticket=ID   conversation with reply form; guests need the magic link key (sc_key)
 *
 * Forms work without JavaScript: POST to the same page, handled on template_redirect, then a
 * redirect on success (post/redirect/get). Spam protection for guests: honeypot, minimum time,
 * rate limit per visitor.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Frontend;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\RateLimiter;
use SupportCaptain\Support\Template;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class Portal {

	public const NONCE       = 'support_captain_portal';
	public const MIN_SECONDS = 3;

	/** Errors and submitted values of the current request (shown again in the form). */
	private ?\WP_Error $errors = null;

	/** @var array<string,string> */
	private array $old = array();

	private string $notice = '';

	public function __construct(
		private TicketService $service,
		private TicketRepository $tickets,
		private Attachments $attachments
	) {}

	public function register( Plugin $plugin ): void {
		add_action( 'template_redirect', array( $this, 'handle_post' ) );
		add_action( 'template_redirect', array( $this, 'private_headers' ), 1 );
		add_action( 'wp_head', array( $this, 'referrer_policy' ), 1 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
	}

	/** Ticket pages are personal: never cached by proxies or page caches. */
	public function private_headers(): void {
		if ( get_query_var( 'sc_ticket' ) || get_query_var( 'sc_view' ) ) {
			nocache_headers();
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- common page cache convention.
			}
		}
	}

	/** The magic link key must not leak to other sites through the Referer header. */
	public function referrer_policy(): void {
		if ( get_query_var( 'sc_key' ) ) {
			echo '<meta name="referrer" content="same-origin">' . "\n";
		}
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function query_vars( array $vars ): array {
		return array_merge( $vars, array( 'sc_ticket', 'sc_key', 'sc_view', 'sc_notice' ) );
	}

	// ---------------------------------------------------------------------
	// POST handling
	// ---------------------------------------------------------------------

	public function handle_post(): void {
		if ( 'POST' !== strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) || ! isset( $_POST['sc_action'] ) ) {
			return;
		}
		$nonce = isset( $_POST['_sc_nonce'] ) ? sanitize_key( wp_unslash( $_POST['_sc_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			$this->errors = new \WP_Error( 'invalid_nonce', __( 'Your session has expired. Please reload the page and try again.', 'support-captain' ) );
			return;
		}
		$action = sanitize_key( wp_unslash( $_POST['sc_action'] ) );
		switch ( $action ) {
			case 'create':
				$this->handle_create();
				break;
			case 'reply':
				$this->handle_reply();
				break;
			case 'close':
				$this->handle_close();
				break;
			case 'lookup':
				$this->handle_lookup();
				break;
		}
	}

	private function handle_create(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle_post().
		$user_id = get_current_user_id();
		$fields  = array( 'subject', 'message', 'email', 'name', 'priority' );
		foreach ( $fields as $field ) {
			$this->old[ $field ] = isset( $_POST[ 'sc_' . $field ] ) ? ( 'message' === $field ? sanitize_textarea_field( wp_unslash( $_POST[ 'sc_' . $field ] ) ) : sanitize_text_field( wp_unslash( $_POST[ 'sc_' . $field ] ) ) ) : '';
		}
		if ( ! $user_id ) {
			if ( ! Settings::bool( 'allow_guest_tickets' ) ) {
				$this->errors = new \WP_Error( 'login_required', __( 'Please log in to open a ticket.', 'support-captain' ) );
				return;
			}
			// Honeypot and minimum time: answer like a success, store nothing.
			$started = isset( $_POST['sc_ts'] ) ? absint( $_POST['sc_ts'] ) : 0;
			if ( ! empty( $_POST['sc_website'] ) || ( time() - $started ) < self::MIN_SECONDS ) {
				$this->redirect( add_query_arg( 'sc_notice', 'created', $this->base_url() ) );
			}
			if ( ! RateLimiter::hit( 'create', Settings::int( 'guest_rate_limit' ) ) ) {
				$this->errors = new \WP_Error( 'rate_limited', __( 'Too many tickets in a short time. Please try again later.', 'support-captain' ) );
				return;
			}
		}
		// phpcs:enable

		$input = array(
			'subject'  => $this->old['subject'],
			'message'  => $this->old['message'],
			'email'    => $user_id ? '' : $this->old['email'],
			'name'     => $user_id ? '' : $this->old['name'],
			'user_id'  => $user_id,
			'priority' => $this->old['priority'],
			'source'   => 'portal',
			'files'    => $this->uploaded_files(),
			'meta'     => array(),
		);
		/**
		 * Input of a ticket from the portal form, after the spam checks (nonce verified). Add
		 * `meta` entries for own fields of support_captain_portal_new_fields_v1, or return a
		 * WP_Error to show it in the form.
		 *
		 * @param array<string,mixed> $input See TicketService::create().
		 */
		$input = apply_filters( 'support_captain_portal_ticket_input_v1', $input );
		if ( is_wp_error( $input ) ) {
			$this->errors = $input;
			return;
		}
		$result = $this->service->create( (array) $input );
		if ( is_wp_error( $result ) ) {
			$this->errors = $result;
			return;
		}
		$id   = (int) $result['ticket']['id'];
		$args = array(
			'sc_ticket' => $id,
			'sc_notice' => 'created',
		);
		if ( ! $user_id && null !== $result['access_key'] ) {
			$args['sc_key'] = $result['access_key'];
		}
		$this->redirect( add_query_arg( $args, $this->base_url() ) );
	}

	private function handle_reply(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle_post().
		$id  = isset( $_POST['sc_ticket'] ) ? absint( $_POST['sc_ticket'] ) : 0;
		$key = isset( $_POST['sc_key'] ) ? sanitize_text_field( wp_unslash( $_POST['sc_key'] ) ) : '';
		$msg = isset( $_POST['sc_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sc_message'] ) ) : '';
		// phpcs:enable
		if ( ! $this->can_access( $id, $key ) ) {
			$this->errors = new \WP_Error( 'forbidden', __( 'You cannot answer this ticket.', 'support-captain' ) );
			return;
		}
		if ( ! get_current_user_id() && ! RateLimiter::hit( 'reply', 30 ) ) {
			$this->errors = new \WP_Error( 'rate_limited', __( 'Too many messages in a short time. Please try again later.', 'support-captain' ) );
			return;
		}
		$this->old['message'] = $msg;
		$result               = $this->service->reply( $id, $msg, 'customer', get_current_user_id() ?: null, false, $this->uploaded_files() );
		if ( is_wp_error( $result ) ) {
			$this->errors = $result;
			return;
		}
		$this->redirect( $this->ticket_url( $id, $key, 'replied' ) );
	}

	/** @return array{enabled:bool,accept:string,max_files:int,max_size:string} */
	private function upload_args( bool $guest ): array {
		return array(
			'enabled'   => $guest ? $this->attachments->allowed_for_guests() : $this->attachments->enabled(),
			'accept'    => $this->attachments->accept_attribute(),
			'max_files' => $this->attachments->max_files(),
			'max_size'  => size_format( $this->attachments->max_bytes() ),
		);
	}

	/** @return array<int,array{name:string,tmp_name:string,size:int,error:int}> */
	private function uploaded_files(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in handle_post(); normalize() keeps only scalar upload fields, Attachments::validate() checks each file.
		return Attachments::normalize( $_FILES['sc_files'] ?? null );
	}

	private function handle_close(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle_post().
		$id  = isset( $_POST['sc_ticket'] ) ? absint( $_POST['sc_ticket'] ) : 0;
		$key = isset( $_POST['sc_key'] ) ? sanitize_text_field( wp_unslash( $_POST['sc_key'] ) ) : '';
		// phpcs:enable
		if ( ! Settings::bool( 'allow_customer_close' ) || ! $this->can_access( $id, $key ) ) {
			$this->errors = new \WP_Error( 'forbidden', __( 'You cannot close this ticket.', 'support-captain' ) );
			return;
		}
		$this->service->change_status( $id, TicketStatus::CLOSED, get_current_user_id() ?: null );
		$this->redirect( $this->ticket_url( $id, $key, 'closed' ) );
	}

	/** Sends the magic links of all tickets of an e-mail address. Always answers neutrally. */
	private function handle_lookup(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_post().
		$email = isset( $_POST['sc_email'] ) ? sanitize_email( wp_unslash( $_POST['sc_email'] ) ) : '';
		$done  = add_query_arg(
			array(
				'sc_view'   => 'lookup',
				'sc_notice' => 'lookup_sent',
			),
			$this->base_url()
		);
		if ( ! is_email( $email ) ) {
			$this->old['email'] = $email;
			$this->errors       = new \WP_Error( 'invalid_email', __( 'Please enter a valid e-mail address.', 'support-captain' ) );
			return;
		}
		if ( ! RateLimiter::hit( 'lookup', 3 ) || ! RateLimiter::hit( 'lookup:' . strtolower( $email ), 3 ) ) {
			$this->redirect( $done );
		}
		$found = $this->tickets->query(
			array(
				'customer_email' => $email,
				'per_page'       => 20,
				'orderby'        => 'updated_gmt',
			)
		)['items'];
		if ( array() !== $found ) {
			$lines = array( __( 'Here are the links to your support tickets:', 'support-captain' ) );
			foreach ( $found as $row ) {
				$lines[] = TicketService::number( (int) $row['id'] ) . ' ' . $row['subject'] . ' (' . TicketStatus::label( (string) $row['status'] ) . ")\n" . $this->service->access_url( (int) $row['id'], true );
			}
			$lines[] = __( 'If you did not ask for this e-mail, you can ignore it.', 'support-captain' );
			wp_mail(
				$email,
				/* translators: %s: site name */
				sprintf( __( 'Your support tickets at %s', 'support-captain' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
				implode( "\n\n", $lines )
			);
		}
		$this->redirect( $done );
	}

	// ---------------------------------------------------------------------
	// Rendering
	// ---------------------------------------------------------------------

	public function render(): string {
		$ticket_id = absint( get_query_var( 'sc_ticket' ) );
		$key       = sanitize_text_field( (string) get_query_var( 'sc_key' ) );
		$view      = sanitize_key( (string) get_query_var( 'sc_view' ) );
		$notice    = sanitize_key( (string) get_query_var( 'sc_notice' ) );
		$user_id   = get_current_user_id();

		$common = array(
			'base_url' => $this->base_url(),
			'errors'   => $this->errors,
			'old'      => $this->old,
			'notice'   => '' !== $this->notice ? $this->notice : $notice,
			'nonce'    => wp_create_nonce( self::NONCE ),
			'user_id'  => $user_id,
			'uploads'  => $this->upload_args( 0 === $user_id ),
		);

		if ( $ticket_id ) {
			if ( ! $this->can_access( $ticket_id, $key ) ) {
				if ( ! $user_id ) {
					return Template::render( 'portal/login.php', $common + array( 'ticket_id' => $ticket_id ) );
				}
				return Template::render( 'portal/denied.php', $common );
			}
			$ticket = $this->service->get( $ticket_id );
			return Template::render(
				'portal/ticket.php',
				$common + array(
					'ticket'    => $ticket,
					'messages'  => $this->service->conversation( $ticket_id ),
					'key'       => $user_id && $this->service->user_can_view( $ticket_id, $user_id ) ? '' : $key,
					'can_close' => Settings::bool( 'allow_customer_close' ) && $ticket && ! TicketStatus::is_closed( (string) $ticket['status'] ),
					'can_reply' => $ticket && ( ! TicketStatus::is_closed( (string) $ticket['status'] ) || Settings::bool( 'reopen_on_customer_reply' ) ),
				)
			);
		}

		if ( 'lookup' === $view ) {
			return Template::render( 'portal/lookup.php', $common );
		}

		$can_create = $user_id || Settings::bool( 'allow_guest_tickets' );
		if ( 'new' === $view || ( ! $user_id && $can_create ) || ( null !== $this->errors && isset( $this->old['subject'] ) ) ) {
			if ( ! $can_create ) {
				return Template::render( 'portal/login.php', $common + array( 'ticket_id' => 0 ) );
			}
			return Template::render(
				'portal/new.php',
				$common + array(
					'priorities'       => TicketStatus::priorities(),
					'default_priority' => Settings::string( 'default_priority' ),
					'live_search'      => Settings::bool( 'kb_live_search' ),
				)
			);
		}

		if ( ! $user_id ) {
			return Template::render( 'portal/login.php', $common + array( 'ticket_id' => 0 ) );
		}

		$list = $this->tickets->query(
			array(
				'customer_user_id' => $user_id,
				'per_page'         => 50,
			)
		);
		return Template::render(
			'portal/list.php',
			$common + array(
				'tickets' => array_map( array( $this->service, 'dto' ), $list['items'] ),
				'total'   => $list['total'],
			)
		);
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private function can_access( int $ticket_id, string $key ): bool {
		if ( ! $ticket_id ) {
			return false;
		}
		$user_id = get_current_user_id();
		if ( $user_id && $this->service->user_can_view( $ticket_id, $user_id ) ) {
			// Agents use the admin; in the portal they see tickets like the customer.
			return true;
		}
		return $this->service->key_matches( $ticket_id, $key );
	}

	/** URL of the page showing the portal (current page, else the configured portal page). */
	public function base_url(): string {
		$url = '';
		if ( is_singular() ) {
			$url = (string) get_permalink();
		}
		if ( '' === $url ) {
			$page = Settings::int( 'portal_page_id' );
			$url  = $page ? (string) get_permalink( $page ) : '';
		}
		/**
		 * Base URL of the portal on the current page (e.g. the "Support" tab in WooCommerce
		 * "My account"). Links and redirects of the portal are built from it.
		 *
		 * @param string $url
		 */
		$url = (string) apply_filters( 'support_captain_portal_base_url_v1', '' !== $url ? $url : home_url( '/' ) );
		return $url;
	}

	private function ticket_url( int $id, string $key, string $notice ): string {
		$args = array(
			'sc_ticket' => $id,
			'sc_notice' => $notice,
		);
		if ( '' !== $key && ! ( get_current_user_id() && $this->service->user_can_view( $id, get_current_user_id() ) ) ) {
			$args['sc_key'] = $key;
		}
		return add_query_arg( $args, $this->base_url() );
	}

	private function redirect( string $url ): never {
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/** True when the current user is a support agent (for hints in templates). */
	public static function is_agent(): bool {
		return current_user_can( Capabilities::HANDLE_TICKETS );
	}
}
