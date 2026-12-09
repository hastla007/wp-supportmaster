<?php
/**
 * Dashboard: simple ticket counters, setup checklist and the latest tickets.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Database\Migrator;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\Integrations\FormCaptain;
use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class DashboardPage {

	public function __construct(
		private TicketRepository $tickets,
		private TicketService $service
	) {}

	public function render(): void {
		$counts = TicketCounts::by_status( $this->tickets, 'dashboard' );
		$base   = array_fill_keys( TicketStatus::BASE, 0 );
		foreach ( $counts as $status => $n ) {
			$base[ TicketStatus::base( (string) $status ) ] += $n;
		}
		$articles = wp_count_posts( PostTypes::POST_TYPE );
		$portal   = Settings::int( 'portal_page_id' );
		$cats     = (int) wp_count_terms( array( 'taxonomy' => PostTypes::TAXONOMY ) );
		?>
		<div class="wrap sc-admin">
			<h1><?php esc_html_e( 'Support Captain', 'support-captain' ); ?></h1>

			<?php if ( '' !== Migrator::last_error() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The database tables of Support Captain could not be created or updated. Please check the database permissions and reload this page.', 'support-captain' ); ?></p></div>
			<?php endif; ?>

			<div class="sc-cards">
				<?php
				$cards = array(
					TicketStatus::OPEN        => array( __( 'Open tickets', 'support-captain' ), 'open' ),
					TicketStatus::IN_PROGRESS => array( __( 'In progress', 'support-captain' ), 'progress' ),
					TicketStatus::CLOSED      => array( __( 'Closed', 'support-captain' ), 'closed' ),
				);
				foreach ( $cards as $status => $card ) :
					$url = add_query_arg(
						array(
							'page'   => Menu::TICKETS,
							'status' => $status,
						),
						admin_url( 'admin.php' )
					);
					?>
					<a class="sc-card sc-card--<?php echo esc_attr( $card[1] ); ?>" href="<?php echo esc_url( $url ); ?>">
						<span class="sc-card__value"><?php echo esc_html( number_format_i18n( $base[ $status ] ) ); ?></span>
						<span class="sc-card__label"><?php echo esc_html( $card[0] ); ?></span>
					</a>
				<?php endforeach; ?>
				<a class="sc-card" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . PostTypes::POST_TYPE ) ); ?>">
					<span class="sc-card__value"><?php echo esc_html( number_format_i18n( (int) ( $articles->publish ?? 0 ) ) ); ?></span>
					<span class="sc-card__label"><?php esc_html_e( 'Published articles', 'support-captain' ); ?></span>
				</a>
			</div>

			<div class="sc-columns">
				<div class="sc-panel">
					<h2><?php esc_html_e( 'Getting started', 'support-captain' ); ?></h2>
					<ul class="sc-checklist">
						<?php
						$this->step( $cats > 0, __( 'Create knowledge base categories', 'support-captain' ), admin_url( 'edit-tags.php?taxonomy=' . PostTypes::TAXONOMY . '&post_type=' . PostTypes::POST_TYPE ) );
						$this->step( (int) ( $articles->publish ?? 0 ) > 0, __( 'Publish your first article', 'support-captain' ), admin_url( 'post-new.php?post_type=' . PostTypes::POST_TYPE ) );
						$this->step( $portal > 0 && 'publish' === get_post_status( $portal ), __( 'Create a page with the ticket portal and select it in the settings', 'support-captain' ), admin_url( 'admin.php?page=' . Menu::SETTINGS ) );
						$this->step( FormCaptain::available(), __( 'Optional: install Form Captain to create tickets from any form', 'support-captain' ), admin_url( 'plugin-install.php?s=form+captain&tab=search&type=term' ) );
						?>
					</ul>
					<p class="description">
						<?php
						printf(
							/* translators: 1: shortcode, 2: shortcode */
							esc_html__( 'Shortcodes: %1$s for the ticket portal, %2$s for the knowledge base on any page. Both are also available as blocks.', 'support-captain' ),
							'<code>[support_captain_portal]</code>',
							'<code>[support_captain_kb]</code>'
						);
						?>
					</p>
				</div>

				<?php if ( current_user_can( Capabilities::HANDLE_TICKETS ) ) : ?>
					<div class="sc-panel">
						<h2><?php esc_html_e( 'Latest activity', 'support-captain' ); ?></h2>
						<?php
						/** This filter is documented in src/Admin/TicketsListTable.php */
						$latest = $this->tickets->query(
							(array) apply_filters(
								'support_captain_admin_ticket_query_v1',
								array(
									'status'   => array_merge( TicketStatus::keys_for_base( TicketStatus::OPEN ), TicketStatus::keys_for_base( TicketStatus::IN_PROGRESS ) ),
									'per_page' => 8,
								)
							)
						)['items'];
						if ( array() === $latest ) {
							echo '<p>' . esc_html__( 'No open tickets. Well done!', 'support-captain' ) . '</p>';
						} else {
							echo '<ul class="sc-latest">';
							foreach ( $latest as $row ) {
								$waiting = 'customer' === $row['last_reply_by'];
								printf(
									'<li><a href="%1$s"><strong>%2$s</strong> %3$s</a> <span class="sc-muted">%4$s</span>%5$s</li>',
									esc_url( admin_url( 'admin.php?page=' . Menu::TICKETS . '&ticket=' . (int) $row['id'] ) ),
									esc_html( TicketService::number( (int) $row['id'] ) ),
									esc_html( (string) $row['subject'] ),
									esc_html( (string) $row['customer_email'] ),
									$waiting ? ' <span class="sc-badge">' . esc_html__( 'Waiting for answer', 'support-captain' ) . '</span>' : ''
								);
							}
							echo '</ul>';
						}
						?>
					</div>
				<?php endif; ?>
			</div>

			<?php
			/**
			 * Extra dashboard panels (Pro: SLA, agent performance, content gaps).
			 */
			do_action( 'support_captain_dashboard_v1' );
			?>
		</div>
		<?php
	}

	private function step( bool $done, string $label, string $url ): void {
		printf(
			'<li class="%1$s"><span class="dashicons %2$s" aria-hidden="true"></span> <a href="%3$s">%4$s</a><span class="screen-reader-text">%5$s</span></li>',
			$done ? 'is-done' : '',
			$done ? 'dashicons-yes-alt' : 'dashicons-marker',
			esc_url( $url ),
			esc_html( $label ),
			$done ? esc_html__( '(done)', 'support-captain' ) : esc_html__( '(open)', 'support-captain' )
		);
	}
}
