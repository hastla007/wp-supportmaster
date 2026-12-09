<?php
/**
 * Tickets of the logged-in customer.
 *
 * Override: <theme>/support-captain/portal/list.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args
 */

use SupportCaptain\Support\Clock;
use SupportCaptain\Support\Template;
use SupportCaptain\Tickets\TicketStatus;

defined( 'ABSPATH' ) || exit;

$sc_tickets = (array) ( $args['tickets'] ?? array() );
$sc_base    = (string) $args['base_url'];
?>
<div class="sc-portal sc-portal--list">
	<?php Template::output( 'portal/notice.php', $args ); ?>
	<div class="sc-portal__bar">
		<h2><?php esc_html_e( 'My tickets', 'support-captain' ); ?></h2>
		<a class="sc-button" href="<?php echo esc_url( add_query_arg( 'sc_view', 'new', $sc_base ) ); ?>"><?php esc_html_e( 'New ticket', 'support-captain' ); ?></a>
	</div>

	<?php if ( array() === $sc_tickets ) : ?>
		<p class="sc-empty"><?php esc_html_e( 'You have no tickets yet.', 'support-captain' ); ?></p>
	<?php else : ?>
		<table class="sc-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Ticket', 'support-captain' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'support-captain' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last activity', 'support-captain' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $sc_tickets as $sc_ticket ) :
					$sc_waiting = 'agent' === $sc_ticket['last_reply_by'] && ! TicketStatus::is_closed( (string) $sc_ticket['status'] );
					?>
					<tr>
						<td>
							<a href="<?php echo esc_url( add_query_arg( 'sc_ticket', (int) $sc_ticket['id'], $sc_base ) ); ?>">
								<span class="sc-ticket-number"><?php echo esc_html( (string) $sc_ticket['number'] ); ?></span>
								<?php echo esc_html( (string) $sc_ticket['subject'] ); ?>
							</a>
							<?php if ( $sc_waiting ) : ?>
								<span class="sc-badge sc-badge--new"><?php esc_html_e( 'New answer', 'support-captain' ); ?></span>
							<?php endif; ?>
						</td>
						<td><span class="sc-status sc-status--<?php echo esc_attr( (string) $sc_ticket['status_base'] ); ?>"><?php echo esc_html( TicketStatus::label( (string) $sc_ticket['status'] ) ); ?></span></td>
						<td><?php echo esc_html( Clock::display( str_replace( array( 'T', 'Z' ), array( ' ', '' ), (string) $sc_ticket['last_reply_gmt'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
