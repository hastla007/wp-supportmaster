<?php
/**
 * Guests request their ticket links by e-mail.
 *
 * Override: <theme>/support-captain/portal/lookup.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args
 */

use SupportCaptain\Support\Template;

defined( 'ABSPATH' ) || exit;
?>
<div class="sc-portal sc-portal--lookup">
	<?php Template::output( 'portal/notice.php', $args ); ?>
	<h2><?php esc_html_e( 'Find my tickets', 'support-captain' ); ?></h2>
	<p><?php esc_html_e( 'Enter the e-mail address you used. We will send you the links to your tickets.', 'support-captain' ); ?></p>
	<form method="post" class="sc-form" action="<?php echo esc_url( add_query_arg( 'sc_view', 'lookup', (string) $args['base_url'] ) ); ?>">
		<input type="hidden" name="sc_action" value="lookup">
		<input type="hidden" name="_sc_nonce" value="<?php echo esc_attr( (string) $args['nonce'] ); ?>">
		<p class="sc-field">
			<label for="sc-lookup-email"><?php esc_html_e( 'E-mail address', 'support-captain' ); ?></label>
			<input type="email" id="sc-lookup-email" name="sc_email" value="<?php echo esc_attr( (string) ( $args['old']['email'] ?? '' ) ); ?>" autocomplete="email" required>
		</p>
		<p class="sc-actions"><button type="submit" class="sc-button"><?php esc_html_e( 'Send links', 'support-captain' ); ?></button></p>
	</form>
	<p><a href="<?php echo esc_url( (string) $args['base_url'] ); ?>">&larr; <?php esc_html_e( 'Back', 'support-captain' ); ?></a></p>
</div>
