<?php
/**
 * "Still need help?" box linking to the ticket portal (only when a portal page is set).
 *
 * Override: <theme>/support-captain/kb/parts/contact.php
 *
 * @package SupportCaptain
 */

use SupportCaptain\Settings\Settings;

defined( 'ABSPATH' ) || exit;

$sc_page = Settings::int( 'portal_page_id' );
$sc_url  = $sc_page ? get_permalink( $sc_page ) : false;
if ( ! $sc_url ) {
	return;
}
?>
<aside class="sc-kb-contact">
	<h2><?php esc_html_e( 'Still need help?', 'support-captain' ); ?></h2>
	<p><?php esc_html_e( 'Our support team is happy to help you personally.', 'support-captain' ); ?></p>
	<a class="sc-button" href="<?php echo esc_url( add_query_arg( 'sc_view', 'new', $sc_url ) ); ?>"><?php esc_html_e( 'Open a ticket', 'support-captain' ); ?></a>
</aside>
