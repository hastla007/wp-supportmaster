<?php
/**
 * Test data for the browser tests (tests/e2e/run.js). Idempotent; prints the IDs as JSON.
 *
 *   php tests/e2e/seed.php /tmp/sc-wp
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

// phpcs:disable -- test script.

$wp_dir = $argv[1] ?? '';
if ( '' === $wp_dir || ! is_file( $wp_dir . '/core/wp-load.php' ) ) {
	fwrite( STDERR, "usage: php tests/e2e/seed.php <dir from bin/test-env.sh>\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $wp_dir . '/core/wp-load.php';

use SupportCaptain\Install\Activator;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Tickets\SavedReplies;
use SupportCaptain\Tickets\TicketService;

global $wpdb;
wp_set_current_user( 1 );

// Offline test site: no update checks, avatars or block directory (they need the internet and
// would put network errors into the browser console and PHP warnings into the log).
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	WPMU_PLUGIN_DIR . '/sc-e2e-offline.php',
	<<<'PHP'
<?php
// Written by tests/e2e/seed.php: keeps the test site offline.
foreach ( array( 'update_core', 'update_plugins', 'update_themes' ) as $sc_transient ) {
	add_filter( 'pre_site_transient_' . $sc_transient, static fn() => (object) array( 'last_checked' => time(), 'updates' => array(), 'response' => array(), 'translations' => array(), 'checked' => array(), 'version_checked' => get_bloginfo( 'version' ) ) );
}
add_filter( 'option_show_avatars', '__return_false' );
add_action( 'init', static function () {
	remove_action( 'enqueue_block_editor_assets', 'wp_enqueue_editor_block_directory_assets' );
} );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	return in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ? $pre : new WP_Error( 'sc_e2e_offline', 'Offline test site.' );
}, 10, 3 );
PHP
);

// Portal page (shortcode) as configured portal page.
$page    = get_page_by_path( 'support' );
$page_id = $page ? (int) $page->ID : (int) wp_insert_post( array( 'post_type' => 'page', 'post_name' => 'support', 'post_title' => 'Support', 'post_content' => '[support_captain_portal]', 'post_status' => 'publish' ) );
Settings::update(
	array(
		'portal_page_id'       => $page_id,
		'allow_guest_tickets'  => 1,
		'attachments_enabled'  => 1,
		'attachments_guests'   => 1,
		'allow_customer_close' => 1,
		'kb_live_search'       => 1,
		'guest_rate_limit'     => 100,
		'notify_email'         => '',
	),
	array( 'portal_page_id', 'allow_guest_tickets', 'attachments_enabled', 'attachments_guests', 'allow_customer_close', 'kb_live_search', 'guest_rate_limit', 'notify_email' )
);

// Knowledge base: one category with three articles about passwords.
$term = term_exists( 'e2e-konto', 'captain_kb_category' );
if ( ! $term ) {
	$term = wp_insert_term( 'E2E Konto', 'captain_kb_category', array( 'slug' => 'e2e-konto' ) );
}
$term_id  = (int) ( is_array( $term ) ? $term['term_id'] : $term );
$articles = array(
	'e2e-passwort-vergessen' => array( 'Password reset guide', 'How to reset a forgotten password in three steps.' ),
	'e2e-passwort-aendern'   => array( 'Password change in the account', 'Change your password under account settings.' ),
	'e2e-passwort-sicher'    => array( 'Password security tips', 'Choose a long password and a password manager.' ),
);
foreach ( $articles as $slug => $data ) {
	if ( ! get_page_by_path( $slug, OBJECT, 'captain_kb' ) ) {
		$id = wp_insert_post( array( 'post_type' => 'captain_kb', 'post_name' => $slug, 'post_title' => $data[0], 'post_content' => $data[1], 'post_status' => 'publish' ) );
		wp_set_object_terms( $id, $term_id, 'captain_kb_category' );
	}
}

// Saved reply for the picker.
$reply = get_posts( array( 'post_type' => SavedReplies::POST_TYPE, 'title' => 'E2E greeting', 'post_status' => 'publish', 'numberposts' => 1 ) );
if ( ! $reply ) {
	wp_insert_post( array( 'post_type' => SavedReplies::POST_TYPE, 'post_title' => 'E2E greeting', 'post_content' => 'Thank you for your patience, we are on it.', 'post_status' => 'publish' ) );
}

// A fresh ticket from a guest for the agent flow.
$service = Plugin::instance()->get( TicketService::class );
$result  = $service->create(
	array(
		'subject' => 'E2E agent ticket ' . gmdate( 'His' ),
		'message' => 'My printer does not print.',
		'email'   => 'e2e-customer@example.com',
		'name'    => 'E2E Customer',
		'source'  => 'portal',
	)
);
if ( is_wp_error( $result ) ) {
	fwrite( STDERR, $result->get_error_message() . "\n" );
	exit( 1 );
}

// No activation redirect, no editor welcome guide, fresh rate limits.
delete_option( Activator::REDIRECT_OPTION );
update_user_meta(
	1,
	$wpdb->get_blog_prefix() . 'persisted_preferences',
	array(
		'core/edit-post' => array( 'welcomeGuide' => false, 'fullscreenMode' => true ),
		'core'           => array( 'enableChoosePatternModal' => false ),
		'_modified'      => gmdate( 'c' ),
	)
);
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%support_captain_rl_%'" );
flush_rewrite_rules( false );

echo wp_json_encode(
	array(
		'portal_page_id' => $page_id,
		'ticket_id'      => (int) $result['ticket']['id'],
		'ticket_subject' => (string) $result['ticket']['subject'],
		'category_slug'  => 'e2e-konto',
	)
) . "\n";
