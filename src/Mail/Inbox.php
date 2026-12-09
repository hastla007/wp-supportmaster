<?php
/**
 * E-mail inbox for one mailbox (decision E-S2): fetches unread mails per IMAP through WP-Cron and
 * turns them into tickets and replies (MailImporter). Also threads outgoing mails: Reply-To on the
 * inbox address, Message-ID, In-Reply-To and References, and a reply marker in the text.
 *
 * Support Captain Pro adds more mailboxes through `support_captain_mailboxes_v1` and other
 * transports (OAuth for Gmail and Microsoft 365) through `support_captain_mail_transport_v1`.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Mail;

use SupportCaptain\Admin\Menu;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;

final class Inbox {

	public const CRON_HOOK     = 'support_captain_mail_fetch';
	public const SCHEDULE      = 'support_captain_mail';
	public const LOCK_OPTION   = 'support_captain_mail_lock';
	public const STATUS_OPTION = 'support_captain_mail_status';
	public const ACTION_TEST   = 'support_captain_mail_test';
	public const ACTION_FETCH  = 'support_captain_mail_fetch_now';

	/** A run that did not finish within this time no longer blocks the next one (seconds). */
	private const LOCK_TTL = 900;

	/** Time budget of one run (seconds). */
	private const TIME_BUDGET = 45;

	/** Larger messages are not fetched (bytes). */
	private const MAX_BYTES = 30 * 1024 * 1024;

	/** A message that fails this often is marked as read and left in the mailbox. */
	private const MAX_ATTEMPTS = 3;

	private bool $message_id_set = false;

	public function __construct( private MailImporter $importer ) {}

	public function register( Plugin $plugin ): void {
		add_filter( 'cron_schedules', array( $this, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- interval from the setting (1–60 minutes).
		add_action( self::CRON_HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'sync_schedule' ), 20 );
		add_filter( 'support_captain_mail_v1', array( $this, 'outgoing' ), 5, 3 );
		add_action( 'phpmailer_init', array( $this, 'phpmailer_init' ) );
		add_action( 'admin_post_' . self::ACTION_TEST, array( $this, 'handle_admin' ) );
		add_action( 'admin_post_' . self::ACTION_FETCH, array( $this, 'handle_admin' ) );
	}

	// ---------------------------------------------------------------------
	// Mailboxes
	// ---------------------------------------------------------------------

	/**
	 * Active mailboxes: id => config (host, port, encryption, user, password, folder, after,
	 * move_folder, address, verify_peer).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function mailboxes(): array {
		$boxes = array();
		if ( Settings::bool( 'mail_in_enabled' ) && '' !== Settings::string( 'mail_in_host' ) && '' !== Settings::string( 'mail_in_user' ) ) {
			$boxes['default'] = $this->default_mailbox();
		}
		/**
		 * Mailboxes the inbox fetches. The core provides at most one ('default'); Support Captain Pro
		 * adds more (e.g. one per department). Same keys as the default entry, optionally `auth`
		 * (`login` or `xoauth2`, then `password` is the access token); with a custom
		 * transport (see support_captain_mail_transport_v1) only `id` and `address` are required.
		 *
		 * @param array<string,array<string,mixed>> $boxes
		 */
		$boxes = apply_filters( 'support_captain_mailboxes_v1', $boxes );
		$out   = array();
		foreach ( is_array( $boxes ) ? $boxes : array() as $id => $box ) {
			if ( is_array( $box ) ) {
				$box['id']           = (string) ( $box['id'] ?? $id );
				$out[ (string) $id ] = $box;
			}
		}
		return $out;
	}

	/**
	 * Configuration of the core mailbox from the settings (also when it is switched off, for the
	 * connection test).
	 *
	 * @return array<string,mixed>
	 */
	public function default_mailbox(): array {
		$user    = Settings::string( 'mail_in_user' );
		$address = Settings::string( 'mail_in_address' );
		return array(
			'id'          => 'default',
			'host'        => Settings::string( 'mail_in_host' ),
			'port'        => Settings::int( 'mail_in_port' ),
			'encryption'  => Settings::string( 'mail_in_encryption' ),
			'user'        => $user,
			'password'    => Secret::decrypt( Settings::string( 'mail_in_password' ) ),
			'folder'      => '' !== Settings::string( 'mail_in_folder' ) ? Settings::string( 'mail_in_folder' ) : 'INBOX',
			'after'       => Settings::string( 'mail_in_after' ),
			'move_folder' => Settings::string( 'mail_in_move_folder' ),
			'address'     => is_email( $address ) ? $address : ( is_email( $user ) ? $user : '' ),
			'verify_peer' => true,
		);
	}

	/** @param array<string,mixed> $mailbox */
	public function transport( array $mailbox ): MailboxTransport {
		/**
		 * Transport for a mailbox (null: the core IMAP client). Support Captain Pro returns an
		 * object implementing SupportCaptain\Mail\MailboxTransport, e.g. for OAuth.
		 *
		 * @param MailboxTransport|null $transport
		 * @param array<string,mixed>   $mailbox
		 */
		$transport = apply_filters( 'support_captain_mail_transport_v1', null, $mailbox );
		if ( $transport instanceof MailboxTransport ) {
			return $transport;
		}
		return self::imap( $mailbox );
	}

	/**
	 * The core IMAP client for a mailbox config, without the transport filter (public as
	 * support_captain_imap_transport_v1()). `auth` = `xoauth2` logs in with the OAuth 2.0 access
	 * token in `password`.
	 *
	 * @param array<string,mixed> $mailbox
	 */
	public static function imap( array $mailbox ): ImapClient {
		return new ImapClient(
			array(
				'host'        => (string) ( $mailbox['host'] ?? '' ),
				'port'        => (int) ( $mailbox['port'] ?? 993 ),
				'encryption'  => (string) ( $mailbox['encryption'] ?? 'ssl' ),
				'user'        => (string) ( $mailbox['user'] ?? '' ),
				'password'    => (string) ( $mailbox['password'] ?? '' ),
				'auth'        => 'xoauth2' === ( $mailbox['auth'] ?? '' ) ? 'xoauth2' : 'login',
				'folder'      => (string) ( $mailbox['folder'] ?? 'INBOX' ),
				'verify_peer' => (bool) ( $mailbox['verify_peer'] ?? true ),
			)
		);
	}

	/** Address customers answer to (Reply-To); '' when the inbox is off. */
	public function reply_address(): string {
		$boxes = $this->mailboxes();
		$box   = $boxes['default'] ?? reset( $boxes );
		$addr  = is_array( $box ) ? (string) ( $box['address'] ?? '' ) : '';
		return is_email( $addr ) ? $addr : '';
	}

	// ---------------------------------------------------------------------
	// Cron
	// ---------------------------------------------------------------------

	/**
	 * @param array<string,array{interval:int,display:string}> $schedules
	 * @return array<string,array{interval:int,display:string}>
	 */
	public function schedules( array $schedules ): array {
		$minutes                     = Settings::int( 'mail_in_interval' );
		$schedules[ self::SCHEDULE ] = array(
			'interval' => $minutes * MINUTE_IN_SECONDS,
			/* translators: %d: minutes */
			'display'  => sprintf( _n( 'Support Captain: every %d minute', 'Support Captain: every %d minutes', $minutes, 'support-captain' ), $minutes ),
		);
		return $schedules;
	}

	/** Schedules the fetch while a mailbox is active, removes it otherwise. */
	public function sync_schedule(): void {
		$active = array() !== $this->mailboxes();
		$next   = wp_next_scheduled( self::CRON_HOOK );
		if ( $active && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::CRON_HOOK );
		} elseif ( ! $active && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Fetches all mailboxes once. A lock prevents parallel runs.
	 *
	 * @return array{locked:bool,fetched:int,created:int,replied:int,skipped:int,failed:int,errors:string[]}
	 */
	public function run(): array {
		$stats = array(
			'locked'  => false,
			'fetched' => 0,
			'created' => 0,
			'replied' => 0,
			'skipped' => 0,
			'failed'  => 0,
			'errors'  => array(),
		);
		if ( ! $this->lock() ) {
			$stats['locked'] = true;
			return $stats;
		}
		try {
			$deadline = time() + self::TIME_BUDGET;
			foreach ( $this->mailboxes() as $mailbox ) {
				$this->fetch_mailbox( $mailbox, $stats, $deadline );
			}
		} finally {
			$this->unlock();
		}
		update_option(
			self::STATUS_OPTION,
			array(
				'time'    => time(),
				'fetched' => $stats['fetched'],
				'created' => $stats['created'],
				'replied' => $stats['replied'],
				'skipped' => $stats['skipped'],
				'failed'  => $stats['failed'],
				'error'   => implode( ' ', $stats['errors'] ),
			),
			false
		);
		return $stats;
	}

	/**
	 * @param array<string,mixed> $mailbox
	 * @param array<string,mixed> $stats
	 */
	private function fetch_mailbox( array $mailbox, array &$stats, int $deadline ): void {
		$transport = $this->transport( $mailbox );
		$open      = $transport->open();
		if ( is_wp_error( $open ) ) {
			$stats['errors'][] = $open->get_error_message();
			return;
		}
		$uids = $transport->unseen( Settings::int( 'mail_in_max' ) );
		if ( is_wp_error( $uids ) ) {
			$stats['errors'][] = $uids->get_error_message();
			$transport->close();
			return;
		}
		foreach ( $uids as $uid ) {
			if ( time() > $deadline ) {
				break;
			}
			if ( $transport->size( $uid ) > self::MAX_BYTES ) {
				$result = array(
					'result'    => 'skipped',
					'reason'    => 'too_large',
					'ticket_id' => 0,
				);
			} else {
				$raw = $transport->fetch( $uid );
				if ( is_wp_error( $raw ) ) {
					$stats['errors'][] = $raw->get_error_message();
					break;
				}
				++$stats['fetched'];
				$result = $this->importer->import( $raw, $mailbox );
			}
			$kind = in_array( $result['result'], array( 'created', 'replied', 'failed' ), true ) ? $result['result'] : 'skipped';
			++$stats[ $kind ];
			/**
			 * An incoming mail was handled. No personal data: the mail itself is not passed.
			 *
			 * @param string $result    created | replied | duplicate | skipped | failed
			 * @param int    $ticket_id Ticket (0 if none).
			 * @param string $mailbox   Mailbox ID.
			 * @param string $reason    Skip reason, author type of a reply or error code.
			 */
			do_action( 'support_captain_mail_processed_v1', $result['result'], $result['ticket_id'], (string) $mailbox['id'], $result['reason'] );
			if ( 'failed' === $result['result'] && $this->attempts( (string) $mailbox['id'], $uid ) < self::MAX_ATTEMPTS ) {
				continue; // Stays unread, next run tries again.
			}
			$done = $this->finish( $transport, $mailbox, $uid );
			if ( is_wp_error( $done ) ) {
				$stats['errors'][] = $done->get_error_message();
			}
		}
		$transport->close();
	}

	/**
	 * After import: move into the folder or mark as read.
	 *
	 * @param array<string,mixed> $mailbox
	 */
	private function finish( MailboxTransport $transport, array $mailbox, int $uid ): true|\WP_Error {
		$folder = trim( (string) ( $mailbox['move_folder'] ?? '' ) );
		if ( 'move' === ( $mailbox['after'] ?? 'seen' ) && '' !== $folder ) {
			$moved = $transport->move( $uid, $folder );
			if ( true === $moved ) {
				return true;
			}
			$seen = $transport->mark_seen( $uid ); // Never fetch it twice, even if moving fails.
			return is_wp_error( $seen ) ? $seen : $moved;
		}
		return $transport->mark_seen( $uid );
	}

	private function attempts( string $mailbox, int $uid ): int {
		$key   = 'support_captain_mail_try_' . md5( $mailbox . '|' . $uid );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, DAY_IN_SECONDS );
		return $count;
	}

	/** Atomic lock row in the options table (INSERT IGNORE), stale after LOCK_TTL. */
	private function lock(): bool {
		global $wpdb;
		$now = time();
		if ( $this->insert_lock( $now ) ) {
			return true;
		}
		$since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		if ( $since > $now - self::LOCK_TTL ) {
			return false;
		}
		// Stale: only the process that removes exactly this value may take over.
		$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, (string) $since ) );
		return $removed && $this->insert_lock( $now );
	}

	private function insert_lock( int $now ): bool {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK_OPTION, (string) $now ) );
		$ok = 1 === (int) $wpdb->rows_affected;
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		return $ok;
	}

	private function unlock(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		wp_cache_delete( self::LOCK_OPTION, 'options' );
	}

	/** Connection test with the saved settings. */
	public function test(): string|\WP_Error {
		$box = $this->mailboxes()['default'] ?? $this->default_mailbox();
		if ( '' === (string) ( $box['host'] ?? '' ) || '' === (string) ( $box['user'] ?? '' ) ) {
			return new \WP_Error( 'mail_config', __( 'Please enter and save the server, user name and password first.', 'support-captain' ) );
		}
		$transport = $this->transport( $box );
		$open      = $transport->open();
		if ( is_wp_error( $open ) ) {
			return $open;
		}
		$uids = $transport->unseen( 1000 );
		$transport->close();
		if ( is_wp_error( $uids ) ) {
			return $uids;
		}
		$count = count( $uids );
		return sprintf(
			/* translators: 1: number of unread mails, 2: folder */
			_n( 'Connection works. %1$d unread message in %2$s.', 'Connection works. %1$d unread messages in %2$s.', $count, 'support-captain' ),
			$count,
			(string) ( $box['folder'] ?? 'INBOX' )
		);
	}

	// ---------------------------------------------------------------------
	// Outgoing mails
	// ---------------------------------------------------------------------

	/**
	 * Threads notification mails and points replies to the inbox.
	 *
	 * @param mixed               $mail
	 * @param string              $kind
	 * @param array<string,mixed> $ticket
	 * @return mixed
	 */
	public function outgoing( mixed $mail, string $kind, array $ticket ): mixed {
		if ( ! is_array( $mail ) || empty( $ticket['id'] ) ) {
			return $mail;
		}
		$id                = (int) $ticket['id'];
		$root              = '<' . MessageIds::root( $id ) . '>';
		$mail['headers']   = (array) ( $mail['headers'] ?? array() );
		$mail['headers'][] = 'Message-ID: <' . MessageIds::create( $id ) . '>';
		$mail['headers'][] = 'In-Reply-To: ' . $root;
		$mail['headers'][] = 'References: ' . $root;
		$mail['headers'][] = 'Auto-Submitted: auto-generated'; // RFC 3834: no auto replies to notifications.
		$address           = $this->reply_address();
		if ( '' !== $address ) {
			$mail['headers'][] = 'Reply-To: ' . $address;
			$mail['body']      = self::marker() . "\n\n" . (string) ( $mail['body'] ?? '' );
		}
		return $mail;
	}

	/** Reply marker; the quote stripper finds it by "##-" and "-##" in any language. */
	public static function marker(): string {
		return '##- ' . __( 'Please type your reply above this line', 'support-captain' ) . ' -##';
	}

	/**
	 * wp_mail() would send a custom Message-ID header twice; PHPMailer takes it as property.
	 *
	 * @param object $phpmailer PHPMailer instance.
	 */
	public function phpmailer_init( object $phpmailer ): void {
		if ( ! method_exists( $phpmailer, 'getCustomHeaders' ) ) {
			return;
		}
		$headers = $phpmailer->getCustomHeaders();
		$found   = '';
		foreach ( $headers as $header ) {
			if ( 0 === strcasecmp( (string) $header[0], 'Message-ID' ) ) {
				$found = trim( (string) $header[1] );
			}
		}
		if ( '' !== $found ) {
			$phpmailer->clearCustomHeaders();
			foreach ( $headers as $header ) {
				if ( 0 !== strcasecmp( (string) $header[0], 'Message-ID' ) ) {
					$phpmailer->addCustomHeader( (string) $header[0], (string) $header[1] );
				}
			}
			$phpmailer->MessageID = $found; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			$this->message_id_set = true;
		} elseif ( $this->message_id_set ) {
			// The global PHPMailer is reused: the next mail gets its own ID again.
			$phpmailer->MessageID = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			$this->message_id_set = false;
		}
	}

	// ---------------------------------------------------------------------
	// Admin
	// ---------------------------------------------------------------------

	/** "Test connection" and "Fetch now" buttons of the settings tab. */
	public function handle_admin(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'support-captain' ), 403 );
		}
		$action = current_action() === 'admin_post_' . self::ACTION_FETCH ? self::ACTION_FETCH : self::ACTION_TEST;
		check_admin_referer( $action );
		if ( self::ACTION_TEST === $action ) {
			$result = $this->test();
			$notice = is_wp_error( $result )
				? array( 'error', $result->get_error_message() )
				: array( 'success', (string) $result );
		} else {
			$stats  = $this->run();
			$notice = $stats['locked']
				? array( 'warning', __( 'A fetch is already running. Please try again in a moment.', 'support-captain' ) )
				: array(
					array() === $stats['errors'] ? 'success' : 'error',
					/* translators: 1: fetched, 2: new tickets, 3: replies, 4: ignored */
					sprintf( __( 'Fetched: %1$d, new tickets: %2$d, replies: %3$d, ignored: %4$d.', 'support-captain' ), $stats['fetched'], $stats['created'], $stats['replied'], $stats['skipped'] ) . ( array() !== $stats['errors'] ? ' ' . implode( ' ', $stats['errors'] ) : '' ),
				);
		}
		set_transient( 'support_captain_mail_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::SETTINGS . '&tab=inbox' ) );
		exit;
	}

	/** Buttons, last run and notices below the inbox settings. */
	public function render_panel(): void {
		$notice = get_transient( 'support_captain_mail_notice_' . get_current_user_id() );
		if ( is_array( $notice ) && 2 === count( $notice ) ) {
			delete_transient( 'support_captain_mail_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( (string) $notice[0] ), esc_html( (string) $notice[1] ) );
		}
		echo '<div class="sc-panel sc-panel--inline">';
		$status = get_option( self::STATUS_OPTION );
		if ( is_array( $status ) && ! empty( $status['time'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: fetched, 3: new tickets, 4: replies, 5: ignored */
					__( 'Last fetch: %1$s – fetched %2$d, new tickets %3$d, replies %4$d, ignored %5$d.', 'support-captain' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['time'] ),
					(int) $status['fetched'],
					(int) $status['created'],
					(int) $status['replied'],
					(int) $status['skipped']
				)
			) . '</p>';
			if ( '' !== (string) ( $status['error'] ?? '' ) ) {
				/* translators: %s: error message */
				echo '<p class="sc-error">' . esc_html( sprintf( __( 'Error: %s', 'support-captain' ), (string) $status['error'] ) ) . '</p>';
			}
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next ) {
			/* translators: %s: date and time */
			echo '<p class="sc-muted">' . esc_html( sprintf( __( 'Next automatic fetch: %s', 'support-captain' ), wp_date( get_option( 'time_format' ), (int) $next ) ) ) . '</p>';
		}
		echo '<p class="sc-muted">' . esc_html__( 'The test uses the saved settings. Mails are matched by the ticket number in the subject or by the reply headers; the sender must be the customer of the ticket. Agents can answer by replying to a notification.', 'support-captain' ) . '</p>';
		foreach ( array(
			self::ACTION_TEST  => __( 'Test connection', 'support-captain' ),
			self::ACTION_FETCH => __( 'Fetch now', 'support-captain' ),
		) as $action => $label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
			wp_nonce_field( $action );
			submit_button( $label, 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
	}
}
