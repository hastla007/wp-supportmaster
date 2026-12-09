<?php
/**
 * Shown when the visitor must log in (or use the magic link from the e-mail).
 *
 * Override: <theme>/support-captain/portal/login.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args
 */

use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Template;

defined( 'ABSPATH' ) || exit;

$sc_return = ! empty( $args['ticket_id'] ) ? add_query_arg( 'sc_ticket', (int) $args['ticket_id'], (string) $args['base_url'] ) : (string) $args['base_url'];
?>
<div class="sc-portal sc-portal--login">
	<?php Template::output( 'portal/notice.php', $args ); ?>
	<h2><?php esc_html_e( 'Support', 'support-captain' ); ?></h2>
	<?php if ( ! empty( $args['ticket_id'] ) ) : ?>
		<p><?php esc_html_e( 'Please log in or open the link from your e-mail to see this ticket.', 'support-captain' ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'Please log in to open and follow your support tickets.', 'support-captain' ); ?></p>
	<?php endif; ?>
	<p class="sc-actions">
		<a class="sc-button" href="<?php echo esc_url( wp_login_url( $sc_return ) ); ?>"><?php esc_html_e( 'Log in', 'support-captain' ); ?></a>
		<?php if ( Settings::bool( 'allow_guest_tickets' ) ) : ?>
			<a class="sc-button sc-button--secondary" href="<?php echo esc_url( add_query_arg( 'sc_view', 'lookup', (string) $args['base_url'] ) ); ?>"><?php esc_html_e( 'Get my ticket links', 'support-captain' ); ?></a>
		<?php endif; ?>
	</p>
</div>
