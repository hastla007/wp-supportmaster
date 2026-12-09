<?php
/**
 * Settings screen with tabs. Pro settings appear as grey hint lines at the end of a tab
 * (decision S1); an add-on adds real fields through `support_captain_settings_fields_v1`.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\Integrations\FormCaptain;
use SupportCaptain\Mail\Inbox;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Tickets\TicketStatus;

final class SettingsPage {

	public const ACTION = 'support_captain_save_settings';

	public function register( Plugin $plugin ): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'save' ) );
	}

	/** @return array<string,string> */
	private function tabs(): array {
		return array(
			'tickets' => __( 'Tickets', 'support-captain' ),
			'mail'    => __( 'E-mails', 'support-captain' ),
			'inbox'   => __( 'Incoming e-mail', 'support-captain' ),
			'kb'      => __( 'Knowledge base', 'support-captain' ),
			'forms'   => __( 'Form Captain', 'support-captain' ),
			'general' => __( 'General', 'support-captain' ),
		);
	}

	/**
	 * Field definitions per tab.
	 *
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private function fields(): array {
		$pages = array( 0 => __( '— select —', 'support-captain' ) );
		foreach ( get_pages( array( 'post_status' => 'publish,private,draft' ) ) as $page ) {
			$pages[ (int) $page->ID ] = $page->post_title;
		}
		$fields = array(
			'tickets' => array(
				'portal_page_id'           => array(
					'type'    => 'select',
					'label'   => __( 'Portal page', 'support-captain' ),
					'options' => $pages,
					'help'    => __( 'The page that contains [support_captain_portal] or the "Ticket portal" block. Links in e-mails point here.', 'support-captain' ),
				),
				'allow_guest_tickets'      => array(
					'type'  => 'checkbox',
					'label' => __( 'Guests may open tickets without an account (access by e-mail link)', 'support-captain' ),
				),
				'guest_rate_limit'         => array(
					'type'  => 'number',
					'label' => __( 'New tickets per visitor and hour', 'support-captain' ),
					'help'  => __( 'Protection against spam for guests (1–100).', 'support-captain' ),
				),
				'default_priority'         => array(
					'type'    => 'select',
					'label'   => __( 'Default priority', 'support-captain' ),
					'options' => TicketStatus::priorities(),
				),
				'allow_customer_close'     => array(
					'type'  => 'checkbox',
					'label' => __( 'Customers may close their own tickets', 'support-captain' ),
				),
				'reopen_on_customer_reply' => array(
					'type'  => 'checkbox',
					'label' => __( 'A customer reply reopens a closed ticket', 'support-captain' ),
				),
				'woo_account_tab'          => array(
					'type'  => 'checkbox',
					'label' => __( 'WooCommerce: show the portal as tab "Support" in "My account"', 'support-captain' ),
					'help'  => __( 'Customers also get a "Get help" button at their orders and can pick the order in the ticket form.', 'support-captain' ),
				),
				'attachments_enabled'      => array(
					'type'  => 'checkbox',
					'label' => __( 'Allow file attachments', 'support-captain' ),
					'help'  => __( 'Files are stored in a private folder and only delivered to people who may see the ticket.', 'support-captain' ),
				),
				'attachments_guests'       => array(
					'type'  => 'checkbox',
					'label' => __( 'Guests may attach files too', 'support-captain' ),
				),
				'attachment_max_files'     => array(
					'type'  => 'number',
					'label' => __( 'Files per message', 'support-captain' ),
					'help'  => __( '1–10.', 'support-captain' ),
				),
				'attachment_max_mb'        => array(
					'type'  => 'number',
					'label' => __( 'Maximum file size in MB', 'support-captain' ),
					/* translators: %s: server upload limit such as "8 MB" */
					'help'  => sprintf( __( '1–64; the server allows at most %s.', 'support-captain' ), size_format( (int) wp_max_upload_size() ) ),
				),
				'attachment_types'         => array(
					'type'  => 'text',
					'label' => __( 'Allowed file extensions', 'support-captain' ),
					'help'  => __( 'Comma separated, e.g. jpg,png,pdf. Scripts, HTML and SVG are always blocked.', 'support-captain' ),
				),
			),
			'mail'    => array(
				'notify_email'          => array(
					'type'  => 'text',
					'label' => __( 'Team address(es)', 'support-captain' ),
					'help'  => __( 'Comma separated. Empty: the administrator e-mail address of the site.', 'support-captain' ),
				),
				'mail_from_name'        => array(
					'type'  => 'text',
					'label' => __( 'Sender name', 'support-captain' ),
					'help'  => __( 'Empty: the site name.', 'support-captain' ),
				),
				'notify_admin_new'      => array(
					'type'  => 'checkbox',
					'label' => __( 'Notify the team about new tickets', 'support-captain' ),
				),
				'notify_admin_reply'    => array(
					'type'  => 'checkbox',
					'label' => __( 'Notify the team about customer replies', 'support-captain' ),
				),
				'notify_customer_new'   => array(
					'type'  => 'checkbox',
					'label' => __( 'Send customers a confirmation with the ticket link', 'support-captain' ),
				),
				'notify_customer_reply' => array(
					'type'  => 'checkbox',
					'label' => __( 'Notify customers about replies of the team', 'support-captain' ),
				),
			),
			'inbox'   => array(
				'mail_in_enabled'     => array(
					'type'  => 'checkbox',
					'label' => __( 'Fetch e-mails from a mailbox and turn them into tickets and replies', 'support-captain' ),
					'help'  => __( 'Replies are matched by the ticket number in the subject; the sender must be the customer of the ticket. Other mails become new tickets.', 'support-captain' ),
				),
				'mail_in_address'     => array(
					'type'  => 'text',
					'label' => __( 'Mailbox address', 'support-captain' ),
					'help'  => __( 'Customers answer to this address (Reply-To of all ticket mails). Empty: the user name, if it is an e-mail address.', 'support-captain' ),
				),
				'mail_in_host'        => array(
					'type'  => 'text',
					'label' => __( 'IMAP server', 'support-captain' ),
					'help'  => __( 'e.g. imap.example.com', 'support-captain' ),
				),
				'mail_in_port'        => array(
					'type'  => 'number',
					'label' => __( 'Port', 'support-captain' ),
					'help'  => __( 'Usually 993 for SSL/TLS and 143 for STARTTLS.', 'support-captain' ),
				),
				'mail_in_encryption'  => array(
					'type'    => 'select',
					'label'   => __( 'Encryption', 'support-captain' ),
					'options' => array(
						'ssl'  => __( 'SSL/TLS', 'support-captain' ),
						'tls'  => __( 'STARTTLS', 'support-captain' ),
						'none' => __( 'None (not recommended)', 'support-captain' ),
					),
				),
				'mail_in_user'        => array(
					'type'  => 'text',
					'label' => __( 'User name', 'support-captain' ),
				),
				'mail_in_password'    => array(
					'type'  => 'password',
					'label' => __( 'Password', 'support-captain' ),
					'help'  => __( 'Stored encrypted with a key of this site. Leave empty to keep the saved password.', 'support-captain' ),
				),
				'mail_in_folder'      => array(
					'type'  => 'text',
					'label' => __( 'Folder', 'support-captain' ),
					'help'  => __( 'Usually INBOX. Only unread messages are fetched.', 'support-captain' ),
				),
				'mail_in_after'       => array(
					'type'    => 'select',
					'label'   => __( 'After fetching', 'support-captain' ),
					'options' => array(
						'seen' => __( 'Mark as read', 'support-captain' ),
						'move' => __( 'Move to folder', 'support-captain' ),
					),
				),
				'mail_in_move_folder' => array(
					'type'  => 'text',
					'label' => __( 'Target folder', 'support-captain' ),
					'help'  => __( 'For "Move to folder", e.g. INBOX.Processed. The folder must exist.', 'support-captain' ),
				),
				'mail_in_interval'    => array(
					'type'  => 'number',
					'label' => __( 'Fetch every … minutes', 'support-captain' ),
					'help'  => __( '1–60. Runs through WP-Cron, so it needs visitors or a real cron job.', 'support-captain' ),
				),
				'mail_in_max'         => array(
					'type'  => 'number',
					'label' => __( 'Mails per fetch', 'support-captain' ),
					'help'  => __( '1–100.', 'support-captain' ),
				),
				'mail_in_rate_limit'  => array(
					'type'  => 'number',
					'label' => __( 'Mails per sender and hour', 'support-captain' ),
					'help'  => __( 'More mails of the same sender are marked as read and ignored (1–100).', 'support-captain' ),
				),
			),
			'kb'      => array(
				'kb_slug'         => array(
					'type'  => 'text',
					'label' => __( 'URL slug', 'support-captain' ),
					'help'  => __( 'e.g. "help" for example.com/help/. Categories use <slug>/category/.', 'support-captain' ),
				),
				'kb_per_page'     => array(
					'type'  => 'number',
					'label' => __( 'Articles per page in categories', 'support-captain' ),
				),
				'kb_live_search'  => array(
					'type'  => 'checkbox',
					'label' => __( 'Live search while typing (also suggests articles in the ticket form)', 'support-captain' ),
				),
				'kb_search_limit' => array(
					'type'  => 'number',
					'label' => __( 'Results in the live search', 'support-captain' ),
				),
				'kb_show_counts'  => array(
					'type'  => 'checkbox',
					'label' => __( 'Show the number of articles per category', 'support-captain' ),
				),
				'kb_schema'       => array(
					'type'  => 'checkbox',
					'label' => __( 'Add structured data (Schema.org) for search engines', 'support-captain' ),
					'help'  => __( 'Article and breadcrumb markup. Skipped automatically when Yoast SEO, Rank Math, SEOPress or All in One SEO is active.', 'support-captain' ),
				),
			),
			'forms'   => array(),
			'general' => array(
				'show_pro_hints'           => array(
					'type'  => 'checkbox',
					'label' => __( 'Show hints on Pro features', 'support-captain' ),
				),
				'remove_data_on_uninstall' => array(
					'type'  => 'checkbox',
					'label' => __( 'Delete all Support Captain data when the plugin is deleted (tickets, articles, categories, settings)', 'support-captain' ),
				),
			),
		);
		if ( ! \SupportCaptain\Integrations\WooCommerce::available() ) {
			unset( $fields['tickets']['woo_account_tab'] );
		}
		/**
		 * Settings fields per tab. Add-ons add fields with their own `get`/`set` callbacks:
		 * [ 'tab' => [ 'key' => [ 'type', 'label', 'help', 'options', 'get' => callable, 'set' => callable ] ] ].
		 * Types: text, number, checkbox, select, password, textarea.
		 *
		 * @param array<string,array<string,array<string,mixed>>> $fields
		 */
		return (array) apply_filters( 'support_captain_settings_fields_v1', $fields );
	}

	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'support-captain' ), 403 );
		}
		$tabs = $this->tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'tickets';
		$tab    = isset( $tabs[ $tab ] ) ? $tab : 'tickets';
		$fields = $this->fields()[ $tab ] ?? array();
		$values = Settings::all();
		?>
		<div class="wrap sc-admin">
			<h1><?php esc_html_e( 'Support Captain settings', 'support-captain' ); ?></h1>
			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['updated'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'support-captain' ) . '</p></div>';
			}
			?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SETTINGS . '&tab=' . $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'forms' === $tab ) : ?>
				<?php $this->render_forms_tab(); ?>
			<?php endif; ?>

			<?php if ( array() !== $fields ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
					<?php wp_nonce_field( self::ACTION ); ?>
					<table class="form-table" role="presentation">
						<?php
						foreach ( $fields as $key => $field ) {
							$value = isset( $field['get'] ) && is_callable( $field['get'] ) ? call_user_func( $field['get'] ) : ( $values[ $key ] ?? '' );
							$this->field( (string) $key, $field, $value );
						}
						?>
					</table>
					<?php submit_button(); ?>
				</form>
			<?php endif; ?>

			<?php if ( 'inbox' === $tab ) : ?>
				<?php Plugin::instance()->get( Inbox::class )->render_panel(); ?>
			<?php endif; ?>

			<?php $this->pro_hints( $tab ); ?>
		</div>
		<?php
	}

	/**
	 * @param array<string,mixed> $field
	 */
	private function field( string $key, array $field, mixed $value ): void {
		$id   = 'sc-' . $key;
		$name = 'sc[' . $key . ']';
		echo '<tr><th scope="row">';
		if ( 'checkbox' !== $field['type'] ) {
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( (string) $field['label'] ) . '</label>';
		}
		echo '</th><td>';
		switch ( $field['type'] ) {
			case 'checkbox':
				printf(
					'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s> %4$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( ! empty( $value ), true, false ),
					esc_html( (string) $field['label'] )
				);
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( (array) $field['options'] as $opt => $label ) {
					printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( (string) $opt ), selected( (string) $value, (string) $opt, false ), esc_html( (string) $label ) );
				}
				echo '</select>';
				break;
			case 'password':
				// The stored password is never sent back to the browser.
				printf(
					'<input type="password" id="%1$s" name="%2$s" value="" class="regular-text" autocomplete="new-password" placeholder="%3$s">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( '' !== (string) $value ? __( 'saved – leave empty to keep', 'support-captain' ) : '' )
				);
				break;
			case 'number':
				printf( '<input type="number" id="%1$s" name="%2$s" value="%3$s" class="small-text" min="0">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'textarea':
				printf( '<textarea id="%1$s" name="%2$s" rows="5" class="large-text code">%3$s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( is_scalar( $value ) ? (string) $value : '' ) );
				break;
			default:
				printf( '<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text">', esc_attr( $id ), esc_attr( $name ), esc_attr( is_scalar( $value ) ? (string) $value : '' ) );
		}
		if ( ! empty( $field['help'] ) ) {
			echo '<p class="description">' . esc_html( (string) $field['help'] ) . '</p>';
		}
		echo '</td></tr>';
	}

	private function pro_hints( string $tab ): void {
		$hints = Settings::visible_pro_hints( $tab );
		if ( array() === $hints ) {
			return;
		}
		echo '<div class="sc-pro-hints">';
		foreach ( $hints as $hint ) {
			printf(
				'<p class="sc-pro-hint"><span class="sc-pro-badge">Pro</span> <strong>%1$s</strong> – %2$s</p>',
				esc_html( $hint['label'] ),
				esc_html( $hint['text'] )
			);
		}
		echo '</div>';
	}

	private function render_forms_tab(): void {
		$fc = Plugin::instance()->get( FormCaptain::class );
		echo '<div class="sc-panel sc-panel--inline">';
		if ( ! FormCaptain::available() ) {
			echo '<p>' . esc_html__( 'Form Captain is not active. With Form Captain, any form can create a support ticket (form action "Create support ticket").', 'support-captain' ) . '</p>';
			echo '</div>';
			return;
		}
		echo '<p>' . esc_html__( 'Form Captain is active. To create tickets from a form:', 'support-captain' ) . '</p><ol>';
		echo '<li>' . esc_html__( 'Activate the connector "Support Captain" in Form Captain → Integrations.', 'support-captain' ) . '</li>';
		echo '<li>' . esc_html__( 'Edit a form, add the action "Create support ticket" and map the fields e-mail, name, subject and message.', 'support-captain' ) . '</li></ol>';

		$forms = $fc->forms_with_tickets();
		echo '<h2>' . esc_html__( 'Forms that create tickets', 'support-captain' ) . '</h2>';
		echo '<p>' . esc_html__( 'Any number of forms can create tickets.', 'support-captain' ) . '</p>';
		if ( array() === $forms ) {
			echo '<p class="sc-muted">' . esc_html__( 'No ticket has been created from a form yet.', 'support-captain' ) . '</p>';
		} else {
			echo '<ul>';
			foreach ( $forms as $form_id => $count ) {
				$form  = function_exists( 'form_captain_get_form_v1' ) ? form_captain_get_form_v1( $form_id ) : null;
				$title = is_array( $form ) ? (string) ( $form['title'] ?? '' ) : '';
				printf(
					'<li>%1$s – %2$s</li>',
					/* translators: 1: form title, 2: form ID */
					esc_html( sprintf( __( '%1$s (ID %2$d)', 'support-captain' ), '' !== $title ? $title : __( 'Form', 'support-captain' ), $form_id ) ),
					/* translators: %d: number of tickets */
					esc_html( sprintf( _n( '%d ticket', '%d tickets', $count, 'support-captain' ), $count ) )
				);
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	public function save(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'support-captain' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$tab    = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'tickets';
		$fields = $this->fields()[ $tab ] ?? array();
		$input  = isset( $_POST['sc'] ) && is_array( $_POST['sc'] ) ? wp_unslash( $_POST['sc'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in Settings::sanitize() or the add-on's setter.

		$core = array();
		foreach ( $fields as $key => $field ) {
			if ( isset( $field['set'] ) && is_callable( $field['set'] ) ) {
				call_user_func( $field['set'], $input[ $key ] ?? null );
				continue;
			}
			$core[] = (string) $key;
		}
		Settings::update( array_intersect_key( (array) $input, array_flip( $core ) ), $core );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::SETTINGS . '&tab=' . $tab . '&updated=1' ) );
		exit;
	}
}
