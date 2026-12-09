<?php
/**
 * Logged-in user opened a ticket that is not theirs.
 *
 * Override: <theme>/support-captain/portal/denied.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="sc-portal sc-portal--denied">
	<div class="sc-notice sc-notice--error" role="alert"><p><?php esc_html_e( 'This ticket does not exist or belongs to another account.', 'support-captain' ); ?></p></div>
	<p><a href="<?php echo esc_url( (string) $args['base_url'] ); ?>">&larr; <?php esc_html_e( 'Back to my tickets', 'support-captain' ); ?></a></p>
</div>
