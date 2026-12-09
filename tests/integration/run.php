<?php
/**
 * Integration tests against a real WordPress (see bin/test-env.sh):
 *
 *   php tests/integration/run.php /tmp/sc-wp
 *
 * Plain PHP on purpose (no PHPUnit/WP test suite, which needs MySQL): every test runs through the
 * public API, the services and the REST server of a booted site. PHP notices and warnings raised
 * in plugin files fail the run.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

// phpcs:disable -- test script.

$wp_dir = $argv[1] ?? '';
if ( '' === $wp_dir || ! is_file( $wp_dir . '/core/wp-load.php' ) ) {
	fwrite( STDERR, "usage: php tests/integration/run.php <dir from bin/test-env.sh>\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8899';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require $wp_dir . '/core/wp-load.php';

use SupportCaptain\Plugin;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\Attachments;

$fixtures = dirname( __DIR__ ) . '/fixtures';
$failures = array();
$passed   = 0;
$notices  = array();
$plugin   = WP_PLUGIN_DIR . '/support-captain/';

set_error_handler(
	static function ( int $no, string $msg, string $file, int $line ) use ( &$notices, $plugin ): bool {
		if ( str_starts_with( $file, $plugin ) ) {
			$notices[] = "$msg in " . substr( $file, strlen( $plugin ) ) . ":$line";
		}
		return false;
	}
);

final class AssertionFailed extends Exception {}
function ok( bool $cond, string $msg = 'assertion failed' ): void {
	if ( ! $cond ) {
		throw new AssertionFailed( $msg );
	}
}
function eq( mixed $expected, mixed $actual, string $msg = '' ): void {
	ok( $expected === $actual, ( '' !== $msg ? $msg . ': ' : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}
function test( string $name, callable $fn ): void {
	global $failures, $passed;
	try {
		$fn();
		++$passed;
		echo "  ✓ $name\n";
	} catch ( Throwable $e ) {
		$failures[] = "$name: " . $e->getMessage();
		echo "  ✗ $name\n      " . $e->getMessage() . "\n";
	} finally {
		wp_set_current_user( 0 );
	}
}
function make_user( string $role ): int {
	static $n = 0;
	++$n;
	$login = 'sc_' . $role . '_' . $n . '_' . wp_rand( 1000, 9999 );
	return (int) wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.com', 'role' => $role ) );
}
function reset_rate_limits(): void {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%support_captain_rl_%'" );
	wp_cache_flush();
}
$svc = Plugin::instance()->get( TicketService::class );
$att = Plugin::instance()->get( Attachments::class );
$ref = static fn(): string => 'test-' . wp_generate_password( 12, false );

echo "Support Captain integration tests\n";

test( 'plugin is active and installed', function () {
	eq( '1.0.0', support_captain_contract_version() );
	eq( 2, (int) get_option( 'support_captain_db_version' ) );
	global $wpdb;
	foreach ( \SupportCaptain\Database\Tables::ALL as $table ) {
		$name = \SupportCaptain\Database\Tables::name( $table );
		eq( $name, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ), 'table' );
	}
	ok( null !== get_role( 'support_captain_agent' ), 'agent role' );
} );

test( 'guest ticket: create, idempotency, validation', function () use ( $ref ) {
	$r = $ref();
	$a = support_captain_create_ticket_v1( array( 'subject' => 'Hilfe', 'message' => 'Text', 'email' => 'guest@example.com', 'name' => 'Gast', 'source' => 'api', 'source_ref' => $r ) );
	ok( ! is_wp_error( $a ), 'created' );
	ok( true === $a['created'] && 40 === strlen( (string) $a['access_key'] ), 'key' );
	eq( 'open', $a['ticket']['status'] );
	$b = support_captain_create_ticket_v1( array( 'subject' => 'Hilfe', 'message' => 'Text', 'email' => 'guest@example.com', 'source_ref' => $r ) );
	ok( false === $b['created'] && $b['ticket']['id'] === $a['ticket']['id'] && null === $b['access_key'], 'idempotent' );
	$c = support_captain_create_ticket_v1( array( 'subject' => '', 'message' => '', 'email' => 'nope' ) );
	ok( is_wp_error( $c ), 'error' );
	eq( array( 'invalid_email', 'missing_subject', 'missing_message' ), $c->get_error_codes() );
} );

test( 'conversation drives the status', function () use ( $svc ) {
	$agent = make_user( 'administrator' );
	$t     = support_captain_create_ticket_v1( array( 'subject' => 'S', 'message' => 'M', 'email' => 'flow@example.com' ) )['ticket'];
	$m     = support_captain_add_reply_v1( $t['id'], 'Antwort', 'agent', $agent );
	ok( ! is_wp_error( $m ), 'reply' );
	eq( 'in_progress', $svc->get( $t['id'] )['status'] );
	eq( true, support_captain_set_status_v1( $t['id'], 'closed', $agent ) );
	ok( null !== $svc->get( $t['id'] )['closed_gmt'], 'closed_gmt' );
	support_captain_add_reply_v1( $t['id'], 'Doch nicht', 'customer' );
	eq( 'open', $svc->get( $t['id'] )['status'], 'customer reply reopens' );
	$note = support_captain_add_reply_v1( $t['id'], 'intern', 'agent', $agent, true );
	eq( false, $note['is_internal'], 'internal notes need an add-on' );
} );

test( 'magic link keys', function () use ( $svc ) {
	$a  = support_captain_create_ticket_v1( array( 'subject' => 'K', 'message' => 'M', 'email' => 'key@example.com' ) );
	$id = $a['ticket']['id'];
	ok( $svc->key_matches( $id, $a['access_key'] ), 'matches' );
	ok( ! $svc->key_matches( $id, 'x' . substr( $a['access_key'], 1 ) ), 'wrong key' );
	$new = $svc->rotate_key( $id );
	ok( ! $svc->key_matches( $id, $a['access_key'] ) && $svc->key_matches( $id, (string) $new ), 'rotated' );
} );

test( 'REST access rules', function () {
	$owner = make_user( 'subscriber' );
	$other = make_user( 'subscriber' );
	$a     = support_captain_create_ticket_v1( array( 'subject' => 'R', 'message' => 'M', 'user_id' => $owner ) );
	$id    = $a['ticket']['id'];
	$get   = static function ( string $route, array $params = array() ): WP_REST_Response {
		$req = new WP_REST_Request( 'GET', $route );
		$req->set_query_params( $params );
		return rest_do_request( $req );
	};
	eq( 401, $get( "/support-captain/v1/tickets/$id" )->get_status(), 'anonymous' );
	eq( 200, $get( "/support-captain/v1/tickets/$id", array( 'key' => $a['access_key'] ) )->get_status(), 'key' );
	wp_set_current_user( $other );
	eq( 403, $get( "/support-captain/v1/tickets/$id" )->get_status(), 'other customer' );
	$list = $get( '/support-captain/v1/tickets' )->get_data();
	ok( array() === array_filter( $list, static fn( $t ) => $t['id'] === $id ), 'list shows own tickets only' );
	wp_set_current_user( $owner );
	eq( 200, $get( "/support-captain/v1/tickets/$id" )->get_status(), 'owner' );
	$req = new WP_REST_Request( 'POST', "/support-captain/v1/tickets/$id/status" );
	$req->set_param( 'status', 'closed' );
	eq( 403, rest_do_request( $req )->get_status(), 'customers cannot set any status' );
} );

test( 'knowledge base search, REST and ability', function () {
	$id = wp_insert_post( array( 'post_type' => 'captain_kb', 'post_title' => 'Passwort zurücksetzen', 'post_content' => 'So setzt du dein Passwort zurück.', 'post_status' => 'publish' ) );
	wp_insert_post( array( 'post_type' => 'captain_kb', 'post_title' => 'Passwort Entwurf', 'post_content' => 'geheim', 'post_status' => 'draft' ) );
	$hits = support_captain_search_kb_v1( 'Passwort', 10 );
	ok( in_array( $id, array_column( $hits, 'id' ), true ), 'found' );
	ok( ! in_array( 'Passwort Entwurf', array_column( $hits, 'title' ), true ), 'drafts hidden' );
	$req = new WP_REST_Request( 'GET', '/support-captain/v1/kb/search' );
	$req->set_param( 'q', 'Passwort' );
	eq( 200, rest_do_request( $req )->get_status() );
	if ( function_exists( 'wp_get_ability' ) ) {
		$res = wp_get_ability( 'support-captain/search-knowledge-base' )->execute( array( 'query' => 'Passwort' ) );
		ok( is_array( $res ) && in_array( $id, array_column( $res, 'id' ), true ), 'ability' );
		$t = support_captain_create_ticket_v1( array( 'subject' => 'A', 'message' => 'M', 'email' => 'ab@example.com' ) )['ticket'];
		ok( is_wp_error( wp_get_ability( 'support-captain/get-ticket' )->execute( array( 'ticket_id' => $t['id'] ) ) ), 'get-ticket needs rights' );
	}
} );

test( 'attachments: accepted, rejected, delivered only with access, deleted with the ticket', function () use ( $svc, $att, $fixtures ) {
	$a = $svc->create( array( 'subject' => 'F', 'message' => 'M', 'email' => 'files@example.com', 'files' => array( array( 'name' => 'pixel.png', 'path' => $fixtures . '/pixel.png' ) ) ) );
	ok( ! is_wp_error( $a ), 'png accepted' );
	$id   = $a['ticket']['id'];
	$rows = $att->rows_for_ticket( $id );
	eq( 1, count( $rows ) );
	$file = $att->path( $rows[0] );
	ok( '' !== $file && is_file( $file ) && ! str_contains( basename( $file ), '.' ), 'stored without extension' );
	ok( is_file( $att->base_dir( false ) . '.htaccess' ), 'deny rules' );
	$bad = $svc->reply( $id, 'x', 'customer', null, false, array( array( 'name' => 'evil.php', 'path' => $fixtures . '/script.php.txt' ) ) );
	ok( is_wp_error( $bad ) && 'file_type' === $bad->get_error_code(), 'php rejected' );
	$fake = $svc->reply( $id, 'x', 'customer', null, false, array( array( 'name' => 'evil.jpg', 'path' => $fixtures . '/script.php.txt' ) ) );
	ok( is_wp_error( $fake ), 'script with image extension rejected' );
	$dl = Plugin::instance()->get( \SupportCaptain\Frontend\FileDownload::class );
	ok( $dl->may_download( $rows[0], $a['access_key'] ), 'guest with key' );
	ok( ! $dl->may_download( $rows[0], '' ), 'guest without key' );
	wp_set_current_user( make_user( 'subscriber' ) );
	ok( ! $dl->may_download( $rows[0], '' ), 'other user' );
	wp_set_current_user( 0 );
	$svc->delete( $id );
	ok( ! is_file( $file ) && array() === $att->rows_for_ticket( $id ), 'deleted' );
} );

test( 'privacy export and erasure', function () use ( $att, $fixtures ) {
	$email   = 'privacy-' . wp_rand() . '@example.com';
	$a       = support_captain_create_ticket_v1( array( 'subject' => 'P', 'message' => 'Meine Adresse', 'email' => $email, 'name' => 'Erika', 'files' => array( array( 'name' => 'doc.pdf', 'path' => $fixtures . '/doc.pdf' ) ) ) );
	$privacy = Plugin::instance()->get( \SupportCaptain\Privacy\PrivacyIntegration::class );
	$export  = $privacy->export( $email );
	ok( str_contains( wp_json_encode( $export ), 'Meine Adresse' ) && str_contains( wp_json_encode( $export ), 'doc.pdf' ), 'export' );
	$privacy->erase( $email );
	$t = support_captain_get_ticket_v1( $a['ticket']['id'], true );
	ok( '' === $t['customer_name'] && str_ends_with( $t['customer_email'], '@invalid.invalid' ), 'anonymized' );
	ok( ! str_contains( $t['messages'][0]['body'], 'Adresse' ), 'message removed' );
	eq( array(), $att->rows_for_ticket( $a['ticket']['id'] ), 'customer files removed' );
} );

test( 'Form Captain action is idempotent and has no form limit', function () {
	$fc  = Plugin::instance()->get( \SupportCaptain\Integrations\FormCaptain::class );
	$job = array( 'idempotency_key' => 'fc-' . wp_rand(), 'form_id' => 7, 'entry_id' => 1, 'settings' => array( 'default_subject' => 'Kontaktformular' ), 'values' => array( 'email' => 'fc@example.com', 'message' => 'Hallo' ) );
	eq( 'created', $fc->create_ticket( $job )['code'] );
	eq( 'already_created', $fc->create_ticket( $job )['code'] );
	foreach ( array( 8, 9, 10 ) as $form ) {
		$job['form_id']         = $form;
		$job['idempotency_key'] = 'fc-' . wp_rand();
		eq( 'created', $fc->create_ticket( $job )['code'], "form $form" );
	}
	eq( 'Kontaktformular', support_captain_get_ticket_v1( (int) $fc->create_ticket( $job )['remote_id'] )['subject'] );
	$job['test_mode'] = true;
	eq( 'test_ok', $fc->create_ticket( $job )['code'] );
} );

test( 'saved replies pass the text filter', function () {
	$agent = make_user( 'administrator' );
	wp_set_current_user( $agent );
	wp_insert_post( array( 'post_type' => 'sc_saved_reply', 'post_title' => 'Gruß', 'post_content' => 'Hallo {name}', 'post_status' => 'publish' ) );
	$cb = static fn( string $text, WP_Post $p, array $t ): string => str_replace( '{name}', $t['customer_name'], $text );
	add_filter( 'support_captain_saved_reply_text_v1', $cb, 10, 3 );
	$list = Plugin::instance()->get( \SupportCaptain\Tickets\SavedReplies::class )->for_ticket( array( 'id' => 1, 'customer_name' => 'Max' ) );
	remove_filter( 'support_captain_saved_reply_text_v1', $cb, 10 );
	ok( in_array( 'Hallo Max', array_column( $list, 'text' ), true ), 'placeholder replaced' );
	wp_set_current_user( make_user( 'subscriber' ) );
	ok( ! current_user_can( 'edit_posts' ) && ! current_user_can( \SupportCaptain\Install\Capabilities::HANDLE_TICKETS ), 'customers cannot manage them' );
} );

test( 'structured data for an article', function () {
	$id    = wp_insert_post( array( 'post_type' => 'captain_kb', 'post_title' => 'Schema', 'post_content' => 'Text', 'post_status' => 'publish' ) );
	$graph = Plugin::instance()->get( \SupportCaptain\KnowledgeBase\StructuredData::class )->article( get_post( $id ) );
	eq( 'TechArticle', $graph[0]['@type'] );
	eq( 'BreadcrumbList', $graph[1]['@type'] );
	eq( 'Schema', end( $graph[1]['itemListElement'] )['name'] );
} );

test( 'ticket meta', function () {
	$a = support_captain_create_ticket_v1( array( 'subject' => 'M', 'message' => 'M', 'email' => 'meta@example.com', 'meta' => array( 'wc_order_id' => '42', 'Bad Key' => 'x' ) ) );
	eq( '42', support_captain_get_ticket_meta_v1( $a['ticket']['id'], 'wc_order_id' ) );
	eq( '', support_captain_get_ticket_meta_v1( $a['ticket']['id'], 'Bad Key' ) );
	eq( false, support_captain_update_ticket_meta_v1( $a['ticket']['id'], 'Bad Key', 'x' ) );
} );

test( 'Awesome Support import keeps the conversation and sends nothing', function () use ( $fixtures ) {
	$customer = make_user( 'subscriber' );
	$ticket   = wp_insert_post( array( 'post_type' => 'ticket', 'post_title' => 'AS Ticket', 'post_content' => '<p>Erste <b>Nachricht</b></p>', 'post_status' => 'processing', 'post_author' => $customer, 'post_date' => '2024-05-01 10:00:00', 'post_date_gmt' => '2024-05-01 08:00:00' ) );
	update_post_meta( $ticket, '_wpas_status', 'open' );
	wp_insert_post( array( 'post_type' => 'ticket_reply', 'post_parent' => $ticket, 'post_content' => 'Antwort', 'post_status' => 'read', 'post_author' => 1, 'post_date' => '2024-05-01 11:00:00', 'post_date_gmt' => '2024-05-01 09:00:00' ) );
	$before = did_action( 'support_captain_ticket_created_v1' );
	$source = Plugin::instance()->get( \SupportCaptain\Import\AwesomeSupportSource::class );
	$first  = $source->run_batch( $ticket - 1, 1 );
	eq( 1, $first['imported'] );
	eq( 1, $source->run_batch( $ticket - 1, 1 )['skipped'], 'second run skips' );
	eq( $before, did_action( 'support_captain_ticket_created_v1' ), 'no events' );
	global $wpdb;
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sc_tickets WHERE source_ref = %s", 'awesome_support:' . $ticket ) );
	$t  = support_captain_get_ticket_v1( $id, true );
	eq( 'in_progress', $t['status'] );
	eq( '2024-05-01T08:00:00Z', $t['created_gmt'] );
	eq( 'Erste Nachricht', $t['messages'][0]['body'] );
	eq( 'agent', $t['messages'][1]['author_type'] );
} );

test( 'settings: filter wins, ranges and tab-wise saving', function () {
	$s = \SupportCaptain\Settings\Settings::class;
	$s::update( array( 'guest_rate_limit' => 999, 'attachment_types' => 'PNG, pdf,,php' ), array( 'guest_rate_limit', 'attachment_types' ) );
	eq( 100, $s::int( 'guest_rate_limit' ), 'clamped' );
	eq( 'png,pdf,php', $s::string( 'attachment_types' ) );
	ok( ! array_key_exists( 'php', Plugin::instance()->get( Attachments::class )->allowed_types() ), 'php stays blocked' );
	$before = $s::bool( 'kb_live_search' );
	$s::update( array(), array( 'notify_admin_new' ) );
	eq( $before, $s::bool( 'kb_live_search' ), 'other tabs untouched' );
	add_filter( 'support_captain_setting_kb_per_page_v1', static fn() => 500 );
	eq( 100, $s::int( 'kb_per_page' ), 'filter value clamped' );
	$s::update( array( 'guest_rate_limit' => 5, 'attachment_types' => 'jpg,jpeg,png,gif,webp,pdf,txt,log,csv,zip,doc,docx,xls,xlsx,odt,ods', 'notify_admin_new' => 1 ), array( 'guest_rate_limit', 'attachment_types', 'notify_admin_new' ) );
} );

test( 'German translations load (du and Sie, plurals, context, block editor)', function () use ( $plugin ) {
	$expect = array(
		'de_DE'        => array( 'Bitte gib einen Betreff ein.', 'Hallo,' ),
		'de_DE_formal' => array( 'Bitte geben Sie einen Betreff ein.', 'Guten Tag,' ),
		'de_CH'        => array( 'Bitte geben Sie einen Betreff ein.', 'Guten Tag,' ),
	);
	foreach ( $expect as $locale => $texts ) {
		unload_textdomain( 'support-captain' );
		// WordPress 6.5+ prefers the .l10n.php file next to the .mo file.
		ok( load_textdomain( 'support-captain', $plugin . "languages/support-captain-$locale.mo", $locale ), "$locale loads" );
		eq( $texts[0], __( 'Please enter a subject.', 'support-captain' ), $locale );
		eq( $texts[1], __( 'Hello,', 'support-captain' ), $locale );
		eq( '3 Tickets', sprintf( _n( '%d ticket', '%d tickets', 3, 'support-captain' ), 3 ), "$locale plural" );
		eq( 'Ticketportal', _x( 'Ticket portal', 'block title', 'support-captain' ), "$locale context" );
		$json = json_decode( (string) file_get_contents( $plugin . "languages/support-captain-$locale-" . md5( 'assets/js/blocks.js' ) . '.json' ), true );
		ok( isset( $json['locale_data']['messages']["block title\x04Ticket portal"] ) || isset( $json['locale_data']['messages']['Ticket portal'] ), "$locale block editor strings" );
	}
	ok( str_contains( __( 'Maximum file size in MB', 'support-captain' ), 'Dateigrösse' ), 'Swiss spelling (ss instead of ß)' );
	unload_textdomain( 'support-captain' );
	eq( 'Please enter a subject.', __( 'Please enter a subject.', 'support-captain' ) );
} );

// ---------------------------------------------------------------------
// Incoming e-mail (one mailbox, E-S2)
// ---------------------------------------------------------------------

use SupportCaptain\Mail\Inbox;
use SupportCaptain\Mail\MailImporter;
use SupportCaptain\Mail\MessageIds;
use SupportCaptain\Mail\MimeParser;
use SupportCaptain\Mail\QuoteStripper;
use SupportCaptain\Settings\Settings;

// Message-IDs get a per-run prefix, so the tests can run again on the same site.
$mail_run     = wp_generate_password( 8, false );
$uniq         = static fn( string $raw ): string => (string) preg_replace( '/^Message-ID: </mi', 'Message-ID: <' . $mail_run . '.', $raw );
$mail_fixture = static fn( string $name, array $vars = array() ): string => $uniq( strtr( (string) file_get_contents( $fixtures . '/mail/' . $name ), $vars ) );
function reset_mail_limits(): void {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%support_captain_mrl_%' OR option_name LIKE '%support_captain_mail_try_%'" );
	wp_cache_flush();
}

test( 'mail: MIME parser decodes headers, charsets, transfer encodings and attachments', function () use ( $mail_fixture ) {
	$m = MimeParser::parse( $mail_fixture( 'reply-thunderbird-de.eml', array( '{{TICKET}}' => '#7' ) ) );
	eq( 'jana@example.org', $m['from_email'] );
	eq( 'Jana Müller', $m['from_name'] );
	eq( 'Re: Antwort zu deinem Ticket #7 – WLAN', $m['subject'] );
	ok( str_ends_with( $m['message_id'], '.a1b2c3@mail.example.org' ), 'Message-ID without brackets' );
	ok( str_starts_with( $m['text'], "Danke, das hat geholfen!\nViele Grüße" ), 'quoted-printable UTF-8: ' . $m['text'] );

	$m = MimeParser::parse( $mail_fixture( 'reply-gmail.eml', array( '{{MSGID}}' => 'sc.1.abc@x' ) ) );
	eq( 'Max Mustermann', $m['from_name'] );
	eq( array( 'sc.1.abc@x' ), $m['in_reply_to'] );
	ok( str_starts_with( $m['text'], "Yes, it works now.\n\nThanks!" ) && ! $m['html'], 'base64 text/plain preferred over HTML' );

	$m = MimeParser::parse( $mail_fixture( 'new-outlook-html.eml' ) );
	eq( 'Rechnung März', $m['subject'] );
	ok( $m['html'], 'text from HTML' );
	ok( str_contains( $m['text'], 'anbei die Rechnung für März – bitte prüfen.' ), 'Windows-1252 HTML: ' . $m['text'] );
	ok( ! str_contains( $m['text'], 'margin' ), 'style dropped' );
	eq( array( 'Rechnung März.pdf', 'evil.php' ), array_column( $m['attachments'], 'name' ), 'RFC 2231 name, inline logo skipped' );
	eq( '%PDF', substr( $m['attachments'][0]['content'], 0, 4 ) );

	$m = MimeParser::parse( $mail_fixture( 'new-with-attachment.eml' ) );
	eq( 'Drucker druckt überhaupt nicht', $m['subject'], 'folded ISO-8859-1 encoded words' );
	eq( 'kunde@example.net', $m['from_email'] );
	eq( 'Klara Kunde', $m['from_name'] );
	ok( str_contains( $m['text'], 'überhaupt' ), '8bit Latin-1 body' );
	eq( 'screen shot.png', $m['attachments'][0]['name'] ?? '' );
	eq( "\x89PNG", substr( $m['attachments'][0]['content'], 0, 4 ) );

	$m = MimeParser::parse( $mail_fixture( 'bounce.eml' ) );
	eq( 'multipart/report', $m['content_type'] );
} );

test( 'mail: quoted text and signatures are cut', function () use ( $mail_fixture ) {
	$strip = static fn( string $f, array $v = array() ): string => QuoteStripper::strip( MimeParser::parse( $mail_fixture( $f, $v ) )['text'] );
	eq( "Danke, das hat geholfen!\nViele Grüße\nJana", $strip( 'reply-thunderbird-de.eml' ) );
	eq( "Yes, it works now.\n\nThanks!", $strip( 'reply-gmail.eml' ), 'wrapped Gmail header' );
	eq( 'Noch eine Frage: geht das auch mit 5 GHz?', $strip( 'reply-marker.eml' ) );
	eq( "Antwort oben\n\nZweite Zeile", QuoteStripper::strip( "Antwort oben\n\nZweite Zeile\n\n-- \nMax Mustermann\nTel. 123" ), 'signature' );
	eq( 'Ok', QuoteStripper::strip( "Ok\n\n" . Inbox::marker() . "\nHallo,\nalter Text" ), 'own marker' );
	eq( 'Erledigt.', QuoteStripper::strip( "Erledigt.\n\nVon: Support <s@example.com>\nGesendet: Montag\nAn: Max\n\nalt" ), 'Outlook block' );
	eq( "Antwort 1\nAntwort 2", QuoteStripper::strip( "> Frage 1\nAntwort 1\n> Frage 2\nAntwort 2" ), 'inline quotes dropped' );
	eq( '> nur Zitat', QuoteStripper::strip( '> nur Zitat' ), 'nothing left: full text stays' );
	$html = MimeParser::html_to_text( '<div>Passt.</div><div class="gmail_quote">On Mon wrote:<blockquote>alt</blockquote></div>' );
	eq( 'Passt.', QuoteStripper::strip( $html ), 'HTML quote' );
} );

test( 'mail: outgoing mails are threaded and point to the inbox', function () {
	Settings::update( array( 'mail_in_enabled' => 1, 'mail_in_host' => '127.0.0.1', 'mail_in_user' => 'support@example.com', 'mail_in_address' => '' ), array( 'mail_in_enabled', 'mail_in_host', 'mail_in_user', 'mail_in_address' ) );
	$sent = array();
	$cb   = static function ( $pre, $atts ) use ( &$sent ) {
		$sent[] = $atts;
		return true;
	};
	add_filter( 'pre_wp_mail', $cb, 10, 2 );
	$t = support_captain_create_ticket_v1( array( 'subject' => 'Threading', 'message' => 'M', 'email' => 'thread@example.org' ) )['ticket'];
	remove_filter( 'pre_wp_mail', $cb, 10 );
	$customer = array_values( array_filter( $sent, static fn( $a ) => in_array( 'thread@example.org', (array) $a['to'], true ) ) )[0] ?? null;
	ok( null !== $customer, 'customer mail sent' );
	$headers = implode( "\n", (array) $customer['headers'] );
	ok( str_contains( $headers, 'Reply-To: support@example.com' ), 'Reply-To: ' . $headers );
	ok( preg_match( '/^Message-ID: <(sc\.' . $t['id'] . '\.[^>]+)>$/m', $headers, $mid ) === 1, 'Message-ID' );
	eq( $t['id'], MessageIds::ticket_id( $mid[1] ), 'own Message-ID resolves' );
	ok( str_contains( $headers, 'In-Reply-To: <' . MessageIds::root( $t['id'] ) . '>' ), 'In-Reply-To' );
	ok( str_contains( $headers, 'Auto-Submitted: auto-generated' ), 'Auto-Submitted' );
	ok( str_starts_with( (string) $customer['message'], '##- ' ), 'reply marker' );
	eq( 0, MessageIds::ticket_id( 'sc.' . $t['id'] . '.0000000000000000@localhost' ), 'forged ID rejected' );

	$mailer = new PHPMailer\PHPMailer\PHPMailer();
	$mailer->addCustomHeader( 'Message-ID', '<x.1@example.com>' );
	$mailer->addCustomHeader( 'References', '<r@example.com>' );
	$inbox = Plugin::instance()->get( Inbox::class );
	$inbox->phpmailer_init( $mailer );
	eq( '<x.1@example.com>', $mailer->MessageID );
	eq( array( 'References' ), array_column( $mailer->getCustomHeaders(), 0 ), 'header moved to the property' );
	$mailer->clearCustomHeaders();
	$inbox->phpmailer_init( $mailer );
	eq( '', $mailer->MessageID, 'next mail gets a fresh ID' );

	Settings::update( array(), array( 'mail_in_enabled' ) );
	add_filter( 'pre_wp_mail', $cb, 10, 2 );
	$sent = array();
	support_captain_create_ticket_v1( array( 'subject' => 'No inbox', 'message' => 'M', 'email' => 'thread@example.org' ) );
	remove_filter( 'pre_wp_mail', $cb, 10 );
	ok( array() !== $sent && ! preg_match( '/^Reply-To:/m', implode( "\n", array_merge( ...array_column( $sent, 'headers' ) ) ) ), 'no Reply-To without inbox' );
} );

test( 'mail: matching, sender check, agents, loops, idempotency and rate limit', function () use ( $mail_fixture, $svc, $uniq ) {
	reset_mail_limits();
	$imp = Plugin::instance()->get( MailImporter::class );
	$box = array( 'id' => 'default', 'address' => 'support@example.com' );
	$import = static fn( string $raw ): array => $imp->import( $uniq( $raw ), $box );
	$t   = support_captain_create_ticket_v1( array( 'subject' => 'WLAN', 'message' => 'Geht nicht', 'email' => 'jana@example.org' ) )['ticket'];
	$raw = $mail_fixture( 'reply-thunderbird-de.eml', array( '{{TICKET}}' => $t['number'] ) );

	$r = $imp->import( $raw, $box );
	eq( array( 'result' => 'replied', 'reason' => 'customer', 'ticket_id' => $t['id'] ), $r );
	$msgs = $svc->conversation( $t['id'] );
	eq( "Danke, das hat geholfen!\nViele Grüße\nJana", end( $msgs )['body'] );
	eq( 'duplicate', $imp->import( $raw, $box )['result'], 'same Message-ID counts once' );

	// Ticket number with a custom format (support_captain_ticket_number_v1).
	$fmt = static fn( $n, $id ) => sprintf( 'SC-2026-%04d', $id );
	add_filter( 'support_captain_ticket_number_v1', $fmt, 10, 2 );
	eq( $t['id'], MailImporter::ticket_from_subject( 'Re: Ihre Anfrage SC-2026-' . sprintf( '%04d', $t['id'] ) . ': WLAN' ) );
	remove_filter( 'support_captain_ticket_number_v1', $fmt, 10 );
	eq( $t['id'] * 10, MailImporter::ticket_from_subject( 'Re: Termin um 12:30 #' . $t['id'] . '0' ), 'no partial numbers' );

	// Same subject, other sender: new ticket instead of a reply.
	$spoof = str_replace( array( 'Jana@Example.org', 'a1b2c3@' ), array( 'mallory@example.org', 'spoof@' ), $raw );
	$r     = $imp->import( $spoof, $box );
	eq( 'created', $r['result'] );
	ok( $r['ticket_id'] !== $t['id'], 'not added to the foreign ticket' );
	eq( 'email', $svc->get( $r['ticket_id'] )['source'] );

	// Agents: only with our signed Message-ID.
	$agent      = make_user( 'administrator' );
	$email      = get_userdata( $agent )->user_email;
	$agent_mail = "Message-ID: <agent-1-{$t['id']}@example.com>\r\nFrom: Agent <$email>\r\nSubject: Re: [Reply {$t['number']}] WLAN\r\nIn-Reply-To: <" . MessageIds::create( $t['id'] ) . ">\r\n\r\nBitte Router neu starten.\r\n\r\nAm Mo. schrieb Jana:\r\n> alt\r\n";
	$r          = $imp->import( $agent_mail, $box );
	eq( 'replied', $r['result'] );
	eq( 'agent', $r['reason'] );
	eq( 'in_progress', $svc->get( $t['id'] )['status'] );
	$msgs = $svc->conversation( $t['id'] );
	eq( 'Bitte Router neu starten.', end( $msgs )['body'] );
	$unsigned = str_replace( array( 'In-Reply-To', 'agent-1-' ), array( 'X-Old', 'agent-2-' ), $agent_mail );
	ok( $imp->import( $unsigned, $box )['ticket_id'] !== $t['id'], 'agent without signed reference: new ticket' );

	// Auto replies, bounces, loops.
	eq( 'auto_reply', $imp->import( $mail_fixture( 'autoreply.eml' ), $box )['reason'] );
	eq( 'bounce', $imp->import( $mail_fixture( 'bounce.eml' ), $box )['reason'] );
	eq( 'loop', $import( "Message-ID: <l@x>\r\nFrom: support@example.com\r\nSubject: Hi\r\n\r\nText" )['reason'] );
	eq( 'bulk', $import( "Message-ID: <b@x>\r\nFrom: news@example.com\r\nPrecedence: bulk\r\nSubject: News\r\n\r\nText" )['reason'] );

	// Rate limit per sender.
	add_filter( 'support_captain_setting_mail_in_rate_limit_v1', static fn() => 1 );
	reset_mail_limits();
	eq( 'created', $import( "Message-ID: <r1@x>\r\nFrom: flood@example.com\r\nSubject: 1\r\n\r\nText" )['result'] );
	eq( 'rate_limited', $import( "Message-ID: <r2@x>\r\nFrom: flood@example.com\r\nSubject: 2\r\n\r\nText" )['reason'] );
	remove_all_filters( 'support_captain_setting_mail_in_rate_limit_v1' );
	reset_mail_limits();
} );

test( 'mail: password is stored encrypted and never shown', function () {
	Settings::update( array( 'mail_in_password' => 'pa ss"<wörd>' ), array( 'mail_in_password' ) );
	$stored = Settings::string( 'mail_in_password' );
	ok( str_starts_with( $stored, 'sc1:' ) && ! str_contains( $stored, 'pa ss' ), 'encrypted' );
	eq( 'pa ss"<wörd>', \SupportCaptain\Mail\Secret::decrypt( $stored ), 'not sanitized as text' );
	Settings::update( array( 'mail_in_password' => '' ), array( 'mail_in_password' ) );
	eq( $stored, Settings::string( 'mail_in_password' ), 'empty keeps the saved password' );
	Settings::update( array( 'mail_in_encryption' => 'rot13', 'mail_in_interval' => 0 ), array( 'mail_in_encryption', 'mail_in_interval' ) );
	eq( 'ssl', Settings::string( 'mail_in_encryption' ) );
	eq( 1, Settings::int( 'mail_in_interval' ) );
	add_filter( 'support_captain_setting_mail_in_interval_v1', static fn() => 999 );
	eq( 60, Settings::int( 'mail_in_interval' ), 'filter, then clamp' );
	remove_all_filters( 'support_captain_setting_mail_in_interval_v1' );
	Settings::update( array( 'mail_in_interval' => 5 ), array( 'mail_in_interval' ) );
	wp_set_current_user( make_user( 'administrator' ) );
	require_once ABSPATH . 'wp-admin/includes/template.php';
	$_GET['tab'] = 'inbox';
	ob_start();
	Plugin::instance()->get( \SupportCaptain\Admin\SettingsPage::class )->render();
	$html = (string) ob_get_clean();
	unset( $_GET['tab'] );
	ok( str_contains( $html, 'name="sc[mail_in_password]" value=""' ), 'password field empty' );
	ok( ! str_contains( $html, $stored ) && ! str_contains( $html, 'pa ss' ), 'neither cipher text nor password in the form' );
	ok( str_contains( $html, Inbox::ACTION_TEST ), 'test button' );
} );

test( 'mail: own IMAP client against a fake server (fetch, threading, flags, move, lock)', function () use ( $mail_fixture, $svc ) {
	reset_mail_limits();
	$dir   = get_temp_dir() . 'sc-imap-' . wp_generate_password( 6, false );
	$state = $dir . '/state.json';
	wp_mkdir_p( $dir . '/box' );
	$start = static function ( array $extra = array() ) use ( $dir, $state ): array {
		$port = 0;
		for ( $i = 0; $i < 20 && ! $port; $i++ ) {
			$try  = wp_rand( 20000, 29999 );
			$sock = @stream_socket_server( "tcp://127.0.0.1:$try" );
			if ( $sock ) {
				fclose( $sock );
				$port = $try;
			}
		}
		$cmd  = array_merge( array( PHP_BINARY, dirname( __DIR__ ) . '/support/fake-imap-server.php', (string) $port, $dir . '/box', $state, 'pa ss"<wörd>' ), $extra );
		$proc = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		ok( 'ready' === trim( (string) fgets( $pipes[1] ) ), 'fake server started' );
		return array( $proc, $port );
	};
	$jana  = support_captain_create_ticket_v1( array( 'subject' => 'WLAN', 'message' => 'Geht nicht', 'email' => 'jana@example.org' ) )['ticket'];
	$max   = support_captain_create_ticket_v1( array( 'subject' => 'Router', 'message' => 'Kaputt', 'email' => 'max@example.net' ) )['ticket'];
	$files = array(
		'01.eml' => $mail_fixture( 'reply-thunderbird-de.eml', array( '{{TICKET}}' => $jana['number'], 'a1b2c3@' => 'srv-a1b2c3@' ) ),
		'02.eml' => $mail_fixture( 'reply-gmail.eml', array( '{{MSGID}}' => MessageIds::create( $max['id'] ) ) ),
		'03.eml' => $mail_fixture( 'new-outlook-html.eml' ),
		'04.eml' => $mail_fixture( 'autoreply.eml' ),
		'05.eml' => $mail_fixture( 'bounce.eml' ),
		'06.eml' => $mail_fixture( 'new-with-attachment.eml' ),
		'07.eml' => $mail_fixture( 'reply-marker.eml', array( '{{TICKET}}' => $jana['number'] ) ),
	);
	foreach ( $files as $name => $raw ) {
		file_put_contents( $dir . '/box/' . $name, $raw );
	}
	[ $proc, $port ] = $start();
	$inbox           = Plugin::instance()->get( Inbox::class );
	global $wpdb;
	try {
		Settings::update(
			array( 'mail_in_enabled' => 1, 'mail_in_host' => '127.0.0.1', 'mail_in_port' => $port, 'mail_in_encryption' => 'none', 'mail_in_user' => 'support@example.com', 'mail_in_password' => 'wrong', 'mail_in_folder' => 'INBOX', 'mail_in_after' => 'seen', 'mail_in_max' => 20 ),
			array( 'mail_in_enabled', 'mail_in_host', 'mail_in_port', 'mail_in_encryption', 'mail_in_user', 'mail_in_password', 'mail_in_folder', 'mail_in_after', 'mail_in_max' )
		);
		$bad = $inbox->test();
		ok( is_wp_error( $bad ) && 'mail_login' === $bad->get_error_code(), 'wrong password reported' );
		Settings::update( array( 'mail_in_password' => 'pa ss"<wörd>' ), array( 'mail_in_password' ) );
		eq( 'Connection works. 7 unread messages in INBOX.', $inbox->test() );

		$inbox->sync_schedule();
		ok( false !== wp_next_scheduled( Inbox::CRON_HOOK ), 'cron scheduled' );
		eq( 300, wp_get_schedules()[ Inbox::SCHEDULE ]['interval'] ?? 0, '5 minutes' );

		$stats = $inbox->run();
		eq( array(), $stats['errors'], 'no errors' );
		eq( 7, $stats['fetched'] );
		eq( 2, $stats['created'] );
		eq( 3, $stats['replied'] );
		eq( 2, $stats['skipped'] );
		$s = json_decode( (string) file_get_contents( $state ), true );
		eq( array( 1, 2, 3, 4, 5, 6, 7 ), array_map( 'intval', $s['seen'] ), 'all marked as read' );
		ok( array() === preg_grep( '/BODY\[\]/', $s['log'] ) && array() !== preg_grep( '/BODY\.PEEK\[\]/', $s['log'] ), 'fetch does not set \\Seen itself' );

		$conv = $svc->conversation( $jana['id'] );
		eq( 3, count( $conv ) );
		eq( 'Noch eine Frage: geht das auch mit 5 GHz?', $conv[2]['body'] );
		$conv = $svc->conversation( $max['id'] );
		eq( "Yes, it works now.\n\nThanks!", $conv[1]['body'], 'matched by In-Reply-To' );

		$new = $wpdb->get_results( "SELECT id, subject, customer_email FROM {$wpdb->prefix}sc_tickets WHERE source = 'email' ORDER BY id DESC LIMIT 2", ARRAY_A );
		$by  = array_column( $new, null, 'customer_email' );
		eq( 'Rechnung März', $by['peter@example.com']['subject'] ?? '' );
		$first = $svc->conversation( (int) $by['peter@example.com']['id'] )[0];
		eq( 1, count( $first['attachments'] ), 'PDF kept, PHP dropped, logo skipped' );
		eq( 'application/pdf', $first['attachments'][0]['mime'] );
		$klara = $svc->conversation( (int) $by['kunde@example.net']['id'] )[0];
		eq( 1, count( $klara['attachments'] ), 'PNG of a guest stored' );
		eq( 'Klara Kunde', $svc->get( (int) $by['kunde@example.net']['id'] )['customer_name'] );

		eq( 0, $inbox->run()['fetched'], 'second run finds nothing new' );
		$status = get_option( Inbox::STATUS_OPTION );
		ok( is_array( $status ) && 0 === $status['fetched'] && '' === $status['error'], 'status stored' );

		// Lock: a running fetch blocks a second one.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Inbox::LOCK_OPTION, (string) time() ) );
		ok( $inbox->run()['locked'], 'locked' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", (string) ( time() - 3600 ), Inbox::LOCK_OPTION ) );
		ok( ! $inbox->run()['locked'], 'stale lock taken over' );
		eq( null, $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Inbox::LOCK_OPTION ) ), 'lock released' );
	} finally {
		proc_terminate( $proc );
		proc_close( $proc );
	}

	// Server without MOVE: COPY, \Deleted and EXPUNGE; a new mail is added between runs.
	array_map( 'unlink', glob( $dir . '/box/*.eml' ) );
	file_put_contents( $dir . '/box/01.eml', "Message-ID: <move-1-{$port}-" . wp_generate_password( 6, false ) . "@example.org>\r\nFrom: move@example.org\r\nSubject: =?utf-8?B?" . base64_encode( 'Verschieben ✓' ) . "?=\r\n\r\nBitte verschieben." );
	[ $proc, $port ] = $start( array( 'nomove' ) );
	try {
		Settings::update( array( 'mail_in_enabled' => 1, 'mail_in_port' => $port, 'mail_in_after' => 'move', 'mail_in_move_folder' => 'Processed' ), array( 'mail_in_enabled', 'mail_in_port', 'mail_in_after', 'mail_in_move_folder' ) );
		$stats = $inbox->run();
		eq( 1, $stats['created'] );
		eq( array(), $stats['errors'] );
		$s = json_decode( (string) file_get_contents( $state ), true );
		eq( array( '1' => 'Processed' ), $s['moved'] );
		eq( array( 1 ), $s['gone'], 'expunged' );
		ok( array() !== preg_grep( '/^SC\d+ UID COPY 1 "Processed"$/', $s['log'] ) && array() !== preg_grep( '/^SC\d+ EXPUNGE$/', $s['log'] ), 'COPY + EXPUNGE without UIDPLUS' );
		eq( 'Verschieben ✓', $wpdb->get_var( "SELECT subject FROM {$wpdb->prefix}sc_tickets WHERE customer_email = 'move@example.org'" ) );
	} finally {
		proc_terminate( $proc );
		proc_close( $proc );
		Settings::update( array( 'mail_in_after' => 'seen', 'mail_in_move_folder' => '', 'mail_in_port' => 993, 'mail_in_encryption' => 'ssl', 'mail_in_host' => '', 'mail_in_user' => '' ), array( 'mail_in_enabled', 'mail_in_after', 'mail_in_move_folder', 'mail_in_port', 'mail_in_encryption', 'mail_in_host', 'mail_in_user' ) );
		$inbox->sync_schedule();
		ok( false === wp_next_scheduled( Inbox::CRON_HOOK ), 'cron removed when off' );
		array_map( 'unlink', glob( $dir . '/box/*' ) ?: array() );
		@unlink( $state );
		@rmdir( $dir . '/box' );
		@rmdir( $dir );
		reset_mail_limits();
	}
} );

reset_rate_limits();
restore_error_handler();
if ( array() !== $notices ) {
	$failures[] = 'PHP notices/warnings in plugin code: ' . implode( ' | ', array_unique( $notices ) );
	echo "  ✗ PHP notices/warnings\n      " . implode( "\n      ", array_unique( $notices ) ) . "\n";
}
printf( "\n%d passed, %d failed\n", $passed, count( $failures ) );
exit( array() === $failures ? 0 : 1 );
