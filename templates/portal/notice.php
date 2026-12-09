<?php
/**
 * Success notices and errors of the portal.
 *
 * Override: <theme>/support-captain/portal/notice.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args notice (string), errors (WP_Error|null)
 */

defined( 'ABSPATH' ) || exit;

$sc_messages = array(
	'created'     => __( 'Thank you! Your ticket has been created. We have sent you a confirmation by e-mail.', 'support-captain' ),
	'replied'     => __( 'Your message has been sent.', 'support-captain' ),
	'closed'      => __( 'The ticket has been closed. You can reopen it by answering.', 'support-captain' ),
	'lookup_sent' => __( 'If there are tickets for this address, we have sent you an e-mail with the links.', 'support-captain' ),
);
$sc_notice   = (string) ( $args['notice'] ?? '' );
$sc_errors   = $args['errors'] ?? null;

if ( isset( $sc_messages[ $sc_notice ] ) ) : ?>
	<div class="sc-notice sc-notice--success" role="status"><p><?php echo esc_html( $sc_messages[ $sc_notice ] ); ?></p></div>
<?php endif; ?>
<?php if ( $sc_errors instanceof WP_Error && $sc_errors->has_errors() ) : ?>
	<div class="sc-notice sc-notice--error" role="alert">
		<ul>
			<?php foreach ( $sc_errors->get_error_messages() as $sc_message ) : ?>
				<li><?php echo esc_html( $sc_message ); ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>
