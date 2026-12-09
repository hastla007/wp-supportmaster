<?php
/**
 * Admin screen "Tickets": list (TicketsListTable) and single ticket with conversation, reply,
 * status and priority. Changes go through admin-post.php with nonces (no business logic here).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\Plugin;
use SupportCaptain\Support\Clock;
use SupportCaptain\Support\Format;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class TicketsPage {

	public const ACTION_REPLY  = 'support_captain_reply';
	public const ACTION_UPDATE = 'support_captain_update_ticket';
	public const ACTION_DELETE = 'support_captain_delete_ticket';
	public const ACTION_BULK   = 'support_captain_bulk_tickets';
	public const ACTION_LINK   = 'support_captain_resend_link';

	public function __construct(
		private TicketService $service,
		private TicketRepository $tickets,
		private Attachments $attachments
	) {}

	private const DRAFT_PREFIX = 'support_captain_reply_draft_';

	/** @var array{ticket:int,message:string,error:string}|null */
	private ?array $draft = null;

	/** Draft and error of a failed reply of the current user (read once). */
	private function failed_reply(): array {
		if ( null === $this->draft ) {
			$key         = self::DRAFT_PREFIX . get_current_user_id();
			$value       = get_transient( $key );
			$this->draft = is_array( $value ) ? $value : array();
			delete_transient( $key );
		}
		return $this->draft;
	}

	private function draft(): string {
		$draft = $this->failed_reply();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id = isset( $_GET['ticket'] ) ? absint( $_GET['ticket'] ) : 0;
		return (int) ( $draft['ticket'] ?? 0 ) === $id ? (string) ( $draft['message'] ?? '' ) : '';
	}

	public function register( Plugin $plugin ): void {
		add_action( 'admin_post_' . self::ACTION_REPLY, array( $this, 'handle_reply' ) );
		add_action( 'admin_post_' . self::ACTION_UPDATE, array( $this, 'handle_update' ) );
		add_action( 'admin_post_' . self::ACTION_DELETE, array( $this, 'handle_delete' ) );
		add_action( 'admin_init', array( $this, 'handle_bulk' ) );
		add_action( 'admin_post_' . self::ACTION_LINK, array( $this, 'handle_resend_link' ) );
	}

	public function render(): void {
		if ( ! current_user_can( Capabilities::HANDLE_TICKETS ) ) {
			wp_die( esc_html__( 'You are not allowed to see tickets.', 'support-captain' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id = isset( $_GET['ticket'] ) ? absint( $_GET['ticket'] ) : 0;
		if ( $id ) {
			$this->render_ticket( $id );
			return;
		}
		$this->render_list();
	}

	private function render_list(): void {
		$table = new TicketsListTable( $this->tickets );
		$table->prepare_items();
		?>
		<div class="wrap sc-admin">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Tickets', 'support-captain' ); ?></h1>
			<hr class="wp-header-end">
			<?php $this->notices(); ?>
			<?php $table->views(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( Menu::TICKETS ); ?>">
				<?php $table->search_box( __( 'Search tickets', 'support-captain' ), 'sc-ticket-search' ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::TICKETS ) ); ?>">
				<input type="hidden" name="sc_bulk" value="1">
				<?php wp_nonce_field( self::ACTION_BULK ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	private function render_ticket( int $id ): void {
		$ticket = $this->service->get( $id );
		if ( ! $ticket ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>' . esc_html__( 'Ticket not found.', 'support-captain' ) . '</p></div></div>';
			return;
		}
		if ( ! $this->service->agent_can_view( $id, get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to see this ticket.', 'support-captain' ), 403 );
		}
		$messages = $this->service->conversation( $id, true );
		$back     = admin_url( 'admin.php?page=' . Menu::TICKETS );
		$customer = $ticket['customer_user_id'] ? get_userdata( (int) $ticket['customer_user_id'] ) : false;
		?>
		<div class="wrap sc-admin sc-ticket-screen">
			<p><a href="<?php echo esc_url( $back ); ?>">&larr; <?php esc_html_e( 'All tickets', 'support-captain' ); ?></a></p>
			<h1>
				<span class="sc-ticket-number"><?php echo esc_html( (string) $ticket['number'] ); ?></span>
				<?php echo esc_html( (string) $ticket['subject'] ); ?>
			</h1>
			<?php $this->notices(); ?>

			<div class="sc-ticket-layout">
				<div class="sc-ticket-main">
					<ol class="sc-conversation">
						<?php foreach ( $messages as $message ) : ?>
							<li class="sc-message sc-message--<?php echo esc_attr( (string) $message['author_type'] ); ?><?php echo $message['is_internal'] ? ' sc-message--internal' : ''; ?>">
								<div class="sc-message__head">
									<strong><?php echo esc_html( $this->author_label( $message, $ticket ) ); ?></strong>
									<?php if ( $message['is_internal'] ) : ?>
										<span class="sc-badge sc-badge--muted"><?php esc_html_e( 'Internal note', 'support-captain' ); ?></span>
									<?php endif; ?>
									<time datetime="<?php echo esc_attr( (string) $message['created_gmt'] ); ?>"><?php echo esc_html( Clock::display( str_replace( array( 'T', 'Z' ), array( ' ', '' ), (string) $message['created_gmt'] ) ) ); ?></time>
								</div>
								<div class="sc-message__body"><?php echo Format::message( (string) $message['body'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
								<?php if ( ! empty( $message['attachments'] ) ) : ?>
									<ul class="sc-attachments">
										<?php foreach ( $message['attachments'] as $file ) : ?>
											<li><span class="dashicons dashicons-paperclip" aria-hidden="true"></span> <a href="<?php echo esc_url( (string) $file['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( (string) $file['name'] ); ?></a> <span class="sc-muted">(<?php echo esc_html( size_format( (int) $file['size'] ) ); ?>)</span></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sc-reply-form" enctype="multipart/form-data">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_REPLY ); ?>">
						<input type="hidden" name="ticket" value="<?php echo esc_attr( (string) $id ); ?>">
						<?php wp_nonce_field( self::ACTION_REPLY . '_' . $id ); ?>
						<h2><label for="sc-reply"><?php esc_html_e( 'Reply', 'support-captain' ); ?></label></h2>
						<?php
						/**
						 * Above the reply box (Pro: saved replies, AI draft, collision warning).
						 *
						 * @param array<string,mixed> $ticket
						 */
						do_action( 'support_captain_admin_reply_tools_v1', $ticket );
						?>
						<textarea id="sc-reply" name="message" rows="8" class="large-text" required><?php echo esc_textarea( $this->draft() ); ?></textarea>
						<?php if ( $this->attachments->enabled() ) : ?>
							<p class="sc-reply-files">
								<label for="sc-reply-files"><?php esc_html_e( 'Attachments', 'support-captain' ); ?></label>
								<input type="file" id="sc-reply-files" name="sc_files[]" multiple accept="<?php echo esc_attr( $this->attachments->accept_attribute() ); ?>">
								<span class="description">
									<?php
									/* translators: 1: number of files, 2: size such as "5 MB" */
									echo esc_html( sprintf( _n( 'Up to %1$d file, max. %2$s each.', 'Up to %1$d files, max. %2$s each.', $this->attachments->max_files(), 'support-captain' ), $this->attachments->max_files(), size_format( $this->attachments->max_bytes() ) ) );
									?>
								</span>
							</p>
						<?php endif; ?>
						<p>
							<label for="sc-reply-status"><?php esc_html_e( 'Then set status', 'support-captain' ); ?></label>
							<select id="sc-reply-status" name="status">
								<option value=""><?php esc_html_e( '— automatic —', 'support-captain' ); ?></option>
								<?php foreach ( TicketStatus::labels() as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( apply_filters( 'support_captain_internal_notes_enabled_v1', false ) ) : ?>
								<label><input type="checkbox" name="internal" value="1"> <?php esc_html_e( 'Internal note (not visible to the customer)', 'support-captain' ); ?></label>
							<?php endif; ?>
						</p>
						<?php submit_button( __( 'Send reply', 'support-captain' ), 'primary', 'submit', false, array( 'id' => 'sc-reply-submit' ) ); ?>
					</form>
				</div>

				<aside class="sc-ticket-side">
					<div class="sc-panel">
						<h2><?php esc_html_e( 'Details', 'support-captain' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_UPDATE ); ?>">
							<input type="hidden" name="ticket" value="<?php echo esc_attr( (string) $id ); ?>">
							<?php wp_nonce_field( self::ACTION_UPDATE . '_' . $id ); ?>
							<p>
								<label for="sc-status"><?php esc_html_e( 'Status', 'support-captain' ); ?></label><br>
								<select id="sc-status" name="status">
									<?php foreach ( TicketStatus::labels() as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $ticket['status'], $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</p>
							<p>
								<label for="sc-priority"><?php esc_html_e( 'Priority', 'support-captain' ); ?></label><br>
								<select id="sc-priority" name="priority">
									<?php foreach ( TicketStatus::priorities() as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $ticket['priority'], $key ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</p>
							<?php
							/**
							 * Further fields in the details box (Pro: assignee, department, custom fields).
							 *
							 * @param array<string,mixed> $ticket
							 */
							do_action( 'support_captain_admin_ticket_fields_v1', $ticket );
							?>
							<?php submit_button( __( 'Update', 'support-captain' ), 'secondary', 'submit', false, array( 'id' => 'sc-update-submit' ) ); ?>
						</form>
					</div>

					<div class="sc-panel">
						<h2><?php esc_html_e( 'Customer', 'support-captain' ); ?></h2>
						<p>
							<?php echo esc_html( '' !== $ticket['customer_name'] ? (string) $ticket['customer_name'] : '—' ); ?><br>
							<a href="mailto:<?php echo esc_attr( (string) $ticket['customer_email'] ); ?>"><?php echo esc_html( (string) $ticket['customer_email'] ); ?></a>
						</p>
						<?php if ( $customer ) : ?>
							<p><a href="<?php echo esc_url( get_edit_user_link( (int) $customer->ID ) ); ?>"><?php esc_html_e( 'User profile', 'support-captain' ); ?></a></p>
						<?php else : ?>
							<p class="sc-muted"><?php esc_html_e( 'Guest (access by e-mail link)', 'support-captain' ); ?></p>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_LINK ); ?>">
								<input type="hidden" name="ticket" value="<?php echo esc_attr( (string) $id ); ?>">
								<?php wp_nonce_field( self::ACTION_LINK . '_' . $id ); ?>
								<button type="submit" class="button-link"><?php esc_html_e( 'Send a new access link (old links stop working)', 'support-captain' ); ?></button>
							</form>
						<?php endif; ?>
						<?php
						/** This filter is documented in src/Admin/TicketsListTable.php */
						$others = $this->tickets->query(
							(array) apply_filters(
								'support_captain_admin_ticket_query_v1',
								array(
									'customer_email' => (string) $ticket['customer_email'],
									'per_page'       => 6,
								)
							)
						);
						if ( $others['total'] > 1 ) :
							?>
							<h3><?php esc_html_e( 'Other tickets', 'support-captain' ); ?></h3>
							<ul>
								<?php
								foreach ( $others['items'] as $other ) :
									if ( (int) $other['id'] === $id ) {
										continue;
									}
									?>
									<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::TICKETS . '&ticket=' . (int) $other['id'] ) ); ?>"><?php echo esc_html( TicketService::number( (int) $other['id'] ) . ' ' . $other['subject'] ); ?></a> <span class="sc-muted">(<?php echo esc_html( TicketStatus::label( (string) $other['status'] ) ); ?>)</span></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>

					<div class="sc-panel">
						<h2><?php esc_html_e( 'Source', 'support-captain' ); ?></h2>
						<p>
							<?php echo esc_html( $this->source_label( (string) $ticket['source'] ) ); ?>
							<?php if ( $ticket['entry_id'] && defined( 'FORM_CAPTAIN_VERSION' ) ) : ?>
								<br><a href="<?php echo esc_url( admin_url( 'admin.php?page=form-captain-entries&entry=' . (int) $ticket['entry_id'] ) ); ?>">
								<?php
								/* translators: %d: entry ID */
								echo esc_html( sprintf( __( 'Form Captain entry #%d', 'support-captain' ), (int) $ticket['entry_id'] ) );
								?>
								</a>
							<?php endif; ?>
						</p>
						<p class="sc-muted">
							<?php
							/* translators: %s: date */
							echo esc_html( sprintf( __( 'Created: %s', 'support-captain' ), Clock::display( str_replace( array( 'T', 'Z' ), array( ' ', '' ), (string) $ticket['created_gmt'] ) ) ) );
							?>
						</p>
					</div>

					<?php
					/**
					 * Extra boxes in the ticket sidebar (Pro: SLA timer, history).
					 *
					 * @param array<string,mixed> $ticket
					 */
					do_action( 'support_captain_admin_ticket_sidebar_v1', $ticket );
					?>

					<?php if ( current_user_can( Capabilities::DELETE_TICKETS ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this ticket and all its messages permanently?', 'support-captain' ) ); ?>');">
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_DELETE ); ?>">
							<input type="hidden" name="ticket" value="<?php echo esc_attr( (string) $id ); ?>">
							<?php wp_nonce_field( self::ACTION_DELETE . '_' . $id ); ?>
							<button type="submit" class="button-link sc-delete"><?php esc_html_e( 'Delete ticket permanently', 'support-captain' ); ?></button>
						</form>
					<?php endif; ?>
				</aside>
			</div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Handlers
	// ---------------------------------------------------------------------

	public function handle_reply(): void {
		$id = $this->guard( self::ACTION_REPLY, Capabilities::HANDLE_TICKETS );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$message  = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$internal = ! empty( $_POST['internal'] );
		// phpcs:enable
		$files  = Attachments::normalize( $_FILES['sc_files'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce in guard(); each file is validated by Attachments.
		$result = $this->service->reply( $id, $message, 'agent', get_current_user_id(), $internal, $files );
		if ( is_wp_error( $result ) ) {
			// Keep the typed answer and show the exact reason (e.g. which file was rejected).
			set_transient(
				self::DRAFT_PREFIX . get_current_user_id(),
				array(
					'ticket'  => $id,
					'message' => $message,
					'error'   => $result->get_error_message(),
				),
				5 * MINUTE_IN_SECONDS
			);
			$this->back( $id, 'error', 'detail' );
		}
		if ( '' !== $status ) {
			$this->service->change_status( $id, $status, get_current_user_id() );
		}
		$this->back( $id, 'replied' );
	}

	public function handle_update(): void {
		$id = $this->guard( self::ACTION_UPDATE, Capabilities::HANDLE_TICKETS );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( isset( $_POST['status'] ) ) {
			$this->service->change_status( $id, sanitize_key( wp_unslash( $_POST['status'] ) ), get_current_user_id() );
		}
		if ( isset( $_POST['priority'] ) ) {
			$this->service->change_priority( $id, sanitize_key( wp_unslash( $_POST['priority'] ) ) );
		}
		// phpcs:enable
		/**
		 * The details box was saved (Pro saves its own fields here; nonce and capability are checked).
		 *
		 * @param int $ticket_id
		 */
		do_action( 'support_captain_admin_ticket_saved_v1', $id );
		$this->back( $id, 'updated' );
	}

	public function handle_delete(): void {
		$id = $this->guard( self::ACTION_DELETE, Capabilities::DELETE_TICKETS );
		$this->service->delete( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::TICKETS . '&sc_msg=deleted' ) );
		exit;
	}

	public function handle_resend_link(): void {
		$id     = $this->guard( self::ACTION_LINK, Capabilities::HANDLE_TICKETS );
		$ticket = $this->service->get( $id );
		$this->service->rotate_key( $id );
		$url = $this->service->access_url( $id, true );
		if ( $ticket && '' !== $url ) {
			wp_mail(
				(string) $ticket['customer_email'],
				/* translators: %s: ticket number */
				sprintf( __( 'Access to your ticket %s', 'support-captain' ), $ticket['number'] ),
				/* translators: 1: ticket subject, 2: URL */
				sprintf( __( "Here is your new link to the ticket \"%1\$s\":\n\n%2\$s\n\nEarlier links no longer work.", 'support-captain' ), $ticket['subject'], $url )
			);
			$this->back( $id, 'link_sent' );
		}
		$this->back( $id, 'error', 'no_portal' );
	}

	/** Bulk actions of the list (WP_List_Table names its selects "action" and "action2"). */
	public function handle_bulk(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- checked below before any change.
		if ( empty( $_POST['sc_bulk'] ) || ! isset( $_GET['page'] ) || Menu::TICKETS !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( Capabilities::HANDLE_TICKETS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'support-captain' ), 403 );
		}
		check_admin_referer( self::ACTION_BULK );
		$action = '';
		foreach ( array( 'action', 'action2' ) as $field ) {
			$value = isset( $_POST[ $field ] ) ? sanitize_key( wp_unslash( $_POST[ $field ] ) ) : '';
			if ( '' !== $value && '-1' !== $value ) {
				$action = $value;
				break;
			}
		}
		$ids = isset( $_POST['ticket_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ticket_ids'] ) ) : array();
		// phpcs:enable
		$done = 0;
		foreach ( array_filter( $ids ) as $id ) {
			if ( ! $this->service->agent_can_view( $id, get_current_user_id() ) ) {
				continue;
			}
			if ( 'delete' === $action && current_user_can( Capabilities::DELETE_TICKETS ) ) {
				$done += $this->service->delete( $id ) ? 1 : 0;
			} elseif ( str_starts_with( $action, 'status_' ) ) {
				$done += true === $this->service->change_status( $id, substr( $action, 7 ), get_current_user_id() ) ? 1 : 0;
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::TICKETS . '&sc_msg=bulk&sc_count=' . $done ) );
		exit;
	}

	/** Checks capability and nonce; returns the ticket ID. */
	private function guard( string $action, string $cap ): int {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'support-captain' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next.
		$id = isset( $_POST['ticket'] ) ? absint( $_POST['ticket'] ) : 0;
		check_admin_referer( $action . '_' . $id );
		if ( ! $this->service->agent_can_view( $id, get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'support-captain' ), 403 );
		}
		return $id;
	}

	private function back( int $id, string $msg, string $code = '' ): never {
		wp_safe_redirect(
			add_query_arg(
				array_filter(
					array(
						'page'    => Menu::TICKETS,
						'ticket'  => $id,
						'sc_msg'  => $msg,
						'sc_code' => $code,
					)
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$msg   = isset( $_GET['sc_msg'] ) ? sanitize_key( wp_unslash( $_GET['sc_msg'] ) ) : '';
		$code  = isset( $_GET['sc_code'] ) ? sanitize_key( wp_unslash( $_GET['sc_code'] ) ) : '';
		$count = isset( $_GET['sc_count'] ) ? absint( $_GET['sc_count'] ) : 0;
		// phpcs:enable
		$texts = array(
			'replied'   => __( 'Reply sent.', 'support-captain' ),
			'updated'   => __( 'Ticket updated.', 'support-captain' ),
			'deleted'   => __( 'Ticket deleted.', 'support-captain' ),
			'link_sent' => __( 'A new access link was sent to the customer.', 'support-captain' ),
			/* translators: %d: number of tickets */
			'bulk'      => sprintf( _n( '%d ticket changed.', '%d tickets changed.', $count, 'support-captain' ), $count ),
		);
		if ( isset( $texts[ $msg ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $texts[ $msg ] ) . '</p></div>';
		} elseif ( 'error' === $msg ) {
			$errors = array(
				'missing_message' => __( 'Please enter a message.', 'support-captain' ),
				'no_portal'       => __( 'No portal page is set in the settings, so there is no link to send.', 'support-captain' ),
			);
			$detail = 'detail' === $code ? (string) ( $this->failed_reply()['error'] ?? '' ) : '';
			echo '<div class="notice notice-error"><p>' . esc_html( '' !== $detail ? $detail : ( $errors[ $code ] ?? __( 'The action failed.', 'support-captain' ) ) ) . '</p></div>';
		}
	}

	/**
	 * @param array<string,mixed> $message
	 * @param array<string,mixed> $ticket
	 */
	private function author_label( array $message, array $ticket ): string {
		if ( 'customer' === $message['author_type'] ) {
			return '' !== $message['author_name'] ? (string) $message['author_name'] : (string) $ticket['customer_email'];
		}
		if ( 'system' === $message['author_type'] ) {
			return __( 'System', 'support-captain' );
		}
		return '' !== $message['author_name'] ? (string) $message['author_name'] : __( 'Agent', 'support-captain' );
	}

	private function source_label( string $source ): string {
		$labels = array(
			'portal'       => __( 'Ticket portal', 'support-captain' ),
			'admin'        => __( 'Admin', 'support-captain' ),
			'form_captain' => __( 'Form Captain form', 'support-captain' ),
			'api'          => __( 'API', 'support-captain' ),
			'email'        => __( 'E-mail', 'support-captain' ),
		);
		return $labels[ $source ] ?? $source;
	}
}
