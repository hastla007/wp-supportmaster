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

test( 'Form Captain action: settings, input filter, meta and files', function () use ( $att, $fixtures ) {
	$fc       = Plugin::instance()->get( \SupportCaptain\Integrations\FormCaptain::class );
	$settings = static fn( array $s ): array => array_merge( $s, array( array( 'key' => 'priority', 'type' => 'text', 'label' => 'dup' ), array( 'key' => 'pro_rules', 'type' => 'text', 'label' => 'Rules' ) ) );
	add_filter( 'support_captain_form_action_settings_v1', $settings );
	$ref  = new ReflectionMethod( $fc, 'settings' );
	$keys = array_column( $ref->invoke( $fc ), 'key' );
	remove_filter( 'support_captain_form_action_settings_v1', $settings );
	eq( array( 'priority', 'default_subject', 'pro_rules' ), $keys, 'extra setting added, duplicate key kept once' );

	$seen  = array();
	$input = static function ( array $in, array $job ) use ( &$seen, $fixtures ): array {
		$seen             = $job;
		$in['meta']       = array( 'cf_order' => 'A-17' );
		$in['email']      = 'attacker@example.com';
		$in['source_ref'] = 'other';
		$in['files']      = array(
			array( 'name' => 'pixel.png', 'path' => $fixtures . '/pixel.png' ),
			array( 'name' => 'evil.php', 'path' => $fixtures . '/script.php.txt' ),
			array( 'name' => 'x.png', 'tmp_name' => '/etc/passwd', 'error' => 0 ),
		);
		return $in;
	};
	add_filter( 'support_captain_form_ticket_input_v1', $input, 10, 2 );
	$key = 'fc-files-' . wp_rand();
	$res = $fc->create_ticket( array( 'idempotency_key' => $key, 'form_id' => 7, 'entry_id' => 5, 'settings' => array( 'pro_rules' => 'x' ), 'values' => array( 'email' => 'fcfiles@example.com', 'message' => 'Mit Datei', 'subject' => 'Upload' ) ) );
	remove_filter( 'support_captain_form_ticket_input_v1', $input, 10 );
	eq( 'created', $res['code'] );
	eq( 'x', $seen['settings']['pro_rules'] ?? null, 'job reaches the filter' );
	$id = (int) $res['remote_id'];
	$t  = support_captain_get_ticket_v1( $id, true );
	eq( 'fcfiles@example.com', $t['customer_email'], 'e-mail stays' );
	eq( 'A-17', support_captain_get_ticket_meta_v1( $id, 'cf_order' ) );
	eq( array( 'pixel.png' ), array_column( $t['messages'][0]['attachments'], 'name' ), 'bad file left out, ticket created' );
	eq( 'already_created', $fc->create_ticket( array( 'idempotency_key' => $key, 'form_id' => 7, 'values' => array( 'email' => 'fcfiles@example.com', 'message' => 'x' ) ) )['code'], 'idempotency key kept' );

	eq( array( 'pixel.png' ), array_column( support_captain_filter_attachments_v1( array( array( 'name' => 'pixel.png', 'path' => $fixtures . '/pixel.png' ), array( 'name' => 'evil.php', 'path' => $fixtures . '/script.php.txt' ), array( 'name' => 'up.png', 'tmp_name' => $fixtures . '/pixel.png' ) ) ), 'name' ), 'public filter' );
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

test( 'suite events: payloads without personal data, one per change', function () use ( $svc, $fixtures ) {
	$se       = \SupportCaptain\Integrations\SuiteEvents::class;
	$hooks    = array( $se::CREATED, $se::REPLIED, $se::STATUS_CHANGED, $se::CLOSED, $se::REOPENED, $se::DELETED );
	$captured = array();
	$cb       = static function ( $payload ) use ( &$captured ) {
		$captured[] = $payload;
	};
	foreach ( $hooks as $hook ) {
		add_action( $hook, $cb, 10, 1 );
	}
	$take = static function () use ( &$captured ): array {
		$out      = $captured;
		$captured = array();
		return $out;
	};
	$markers = array( 'Geheim-Betreff-42', 'Geheimtext-Inhalt-42', 'Erika Mustermann', 'erika.marker@example.com' );
	$agent   = make_user( 'administrator' );

	$res = $svc->create( array( 'subject' => $markers[0], 'message' => $markers[1], 'name' => $markers[2], 'email' => $markers[3], 'source' => 'portal', 'department' => 'Abteilung mit Leerzeichen', 'files' => array( array( 'name' => 'pixel.png', 'path' => $fixtures . '/pixel.png' ) ) ) );
	$id  = (int) $res['ticket']['id'];
	$key = (string) $res['access_key'];
	$evs = $take();
	eq( 1, count( $evs ), 'one event on create' );
	$c = $evs[0];
	eq( $se::SCHEMA, $c['schema'] );
	eq( 'created', $c['event'] );
	eq( $id, $c['ticket_id'] );
	eq( array( 'schema', 'event', 'ticket_id', 'occurred_at', 'actor_user_id', 'status', 'status_base', 'priority', 'department', 'has_account', 'customer_user_id', 'assignee_user_id', 'source', 'form_id' ), array_keys( $c ), 'created: exactly the allowed keys' );
	eq( 'open', $c['status'] );
	eq( 'portal', $c['source'] );
	eq( null, $c['department'], 'a department label is free text and stays out' );
	eq( false, $c['has_account'] );
	eq( null, $c['actor_user_id'], 'guest: no actor' );
	ok( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $c['occurred_at'] ), 'occurred_at in UTC with Z' );

	$svc->reply( $id, 'Antwort ' . $markers[1], 'agent', $agent, false, array( array( 'name' => 'doc.pdf', 'path' => $fixtures . '/doc.pdf' ) ) );
	$evs = $take();
	eq( array( 'status_changed', 'replied' ), array_column( $evs, 'event' ), 'agent reply: status follows, then the reply' );
	eq( array( 'open', 'in_progress' ), array( $evs[0]['previous_status'], $evs[0]['status'] ) );
	eq( $agent, $evs[0]['actor_user_id'] );
	$r = $evs[1];
	eq( 'agent', $r['author_type'] );
	eq( false, $r['is_internal'] );
	eq( 1, $r['attachment_count'] );
	ok( is_int( $r['message_id'] ) && $r['message_id'] > 0, 'message id' );
	eq( $agent, $r['actor_user_id'] );
	ok( ! array_key_exists( 'source', $r ), 'source only on create' );

	$svc->change_status( $id, 'closed', $agent );
	eq( array( 'status_changed', 'closed' ), array_column( $evs = $take(), 'event' ), 'close: status_changed and closed' );
	eq( 'closed', $evs[1]['status_base'] );
	eq( 'in_progress', $evs[1]['previous_status'] );

	$svc->reply( $id, 'Kunde ' . $markers[1], 'customer' );
	$evs = $take();
	eq( array( 'status_changed', 'reopened', 'replied' ), array_column( $evs, 'event' ), 'customer reply reopens' );
	eq( 'customer', $evs[2]['author_type'] );
	eq( null, $evs[2]['actor_user_id'], 'guest reply: no actor' );

	$svc->change_status( $id, 'in_progress', $agent );
	eq( array( 'status_changed' ), array_column( $take(), 'event' ), 'open -> in progress: no closed, no reopened' );
	$svc->change_status( $id, 'in_progress', $agent );
	eq( array(), $take(), 'same status: nothing' );

	$json = (string) wp_json_encode( $captured );
	wp_set_current_user( $agent );
	$svc->delete( $id );
	$evs = $take();
	eq( array( 'deleted' ), array_column( $evs, 'event' ) );
	eq( array( 'schema', 'event', 'ticket_id', 'occurred_at', 'actor_user_id' ), array_keys( $evs[0] ), 'deleted: only the routing keys' );
	eq( $agent, $evs[0]['actor_user_id'] );
	wp_set_current_user( 0 );

	// Customer with an account, created through the public function.
	$customer = make_user( 'subscriber' );
	wp_set_current_user( $customer );
	$own = support_captain_create_ticket_v1( array( 'subject' => $markers[0], 'message' => $markers[1], 'user_id' => $customer, 'source' => 'api', 'department' => 'billing' ) );
	$evs = $take();
	eq( true, $evs[0]['has_account'] );
	eq( $customer, $evs[0]['customer_user_id'] );
	eq( $customer, $evs[0]['actor_user_id'] );
	eq( 'billing', $evs[0]['department'], 'a department key passes' );
	eq( 'api', $evs[0]['source'] );
	wp_set_current_user( 0 );

	// No payload carries a marker, the access key, a link or an address.
	$all = $json . wp_json_encode( $evs );
	foreach ( array_merge( $markers, array( $key, 'sc_key', 'http', '@', 'pixel.png', 'doc.pdf' ) ) as $marker ) {
		ok( ! str_contains( $all, $marker ), 'payload contains ' . $marker );
	}
	// Values are scalars or null only (flat payload).
	foreach ( array_merge( $evs, array( $c, $r ) ) as $payload ) {
		foreach ( $payload as $k => $v ) {
			ok( null === $v || is_scalar( $v ), "flat value for $k" );
		}
	}
	foreach ( $hooks as $hook ) {
		remove_action( $hook, $cb, 10 );
	}
	support_captain_set_status_v1( (int) $own['ticket']['id'], 'closed' );
} );

test( 'suite events: a failing listener does not undo the change', function () use ( $svc ) {
	$boom = static function () {
		throw new RuntimeException( 'listener failed' );
	};
	global $wpdb;
	$count = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sc_tickets WHERE customer_email = %s", 'boom@example.com' ) );
	$before = $count();
	add_action( \SupportCaptain\Integrations\SuiteEvents::CREATED, $boom );
	$thrown = false;
	try {
		$svc->create( array( 'subject' => 'S', 'message' => 'M', 'email' => 'boom@example.com' ) );
	} catch ( RuntimeException $e ) {
		$thrown = true;
	}
	remove_action( \SupportCaptain\Integrations\SuiteEvents::CREATED, $boom );
	ok( $count() === $before + 1, 'ticket stays saved' );
	ok( $thrown, 'WordPress passes the exception on; the write happened before' );
} );

test( 'Awesome Support import keeps the conversation and sends nothing', function () use ( $fixtures ) {
	$customer = make_user( 'subscriber' );
	$ticket   = wp_insert_post( array( 'post_type' => 'ticket', 'post_title' => 'AS Ticket', 'post_content' => '<p>Erste <b>Nachricht</b></p>', 'post_status' => 'processing', 'post_author' => $customer, 'post_date' => '2024-05-01 10:00:00', 'post_date_gmt' => '2024-05-01 08:00:00' ) );
	update_post_meta( $ticket, '_wpas_status', 'open' );
	wp_insert_post( array( 'post_type' => 'ticket_reply', 'post_parent' => $ticket, 'post_content' => 'Antwort', 'post_status' => 'read', 'post_author' => 1, 'post_date' => '2024-05-01 11:00:00', 'post_date_gmt' => '2024-05-01 09:00:00' ) );
	$before = did_action( 'support_captain_ticket_created_v1' );
	$se     = \SupportCaptain\Integrations\SuiteEvents::class;
	$events = array_map( 'did_action', array( $se::CREATED, $se::REPLIED, $se::STATUS_CHANGED, $se::CLOSED, $se::REOPENED ) );
	$source = Plugin::instance()->get( \SupportCaptain\Import\AwesomeSupportSource::class );
	$first  = $source->run_batch( $ticket - 1, 1 );
	eq( 1, $first['imported'] );
	eq( 1, $source->run_batch( $ticket - 1, 1 )['skipped'], 'second run skips' );
	eq( $before, did_action( 'support_captain_ticket_created_v1' ), 'no events' );
	eq( $events, array_map( 'did_action', array( $se::CREATED, $se::REPLIED, $se::STATUS_CHANGED, $se::CLOSED, $se::REOPENED ) ), 'no suite events from an import' );
	global $wpdb;
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sc_tickets WHERE source_ref = %s", 'awesome_support:' . $ticket ) );
	$t  = support_captain_get_ticket_v1( $id, true );
	eq( 'in_progress', $t['status'] );
	eq( '2024-05-01T08:00:00Z', $t['created_gmt'] );
	eq( 'Erste Nachricht', $t['messages'][0]['body'] );
	eq( 'agent', $t['messages'][1]['author_type'] );
} );

/**
 * Helpers for the help desk imports: a mail and event counter around the import and a file in
 * the uploads folder. The tables of the other plugins are created in the tests with the schema
 * from their source (see the docblocks of the Import\*Source classes).
 */
function import_env( callable $fn ): void {
	$mails = 0;
	$count = static function () use ( &$mails ) {
		++$mails;
		return true;
	};
	$tz = get_option( 'timezone_string' );
	update_option( 'timezone_string', 'Europe/Berlin' );
	add_filter( 'pre_wp_mail', $count );
	$events = did_action( 'support_captain_ticket_created_v1' ) + did_action( 'support_captain_reply_added_v1' ) + did_action( 'support_captain_ticket_status_changed_v1' );
	try {
		$fn();
	} finally {
		remove_filter( 'pre_wp_mail', $count );
		update_option( 'timezone_string', $tz );
	}
	eq( 0, $mails, 'no e-mails' );
	eq( $events, did_action( 'support_captain_ticket_created_v1' ) + did_action( 'support_captain_reply_added_v1' ) + did_action( 'support_captain_ticket_status_changed_v1' ), 'no events' );
}
function import_file( string $fixture, string $relative ): string {
	$path = wp_upload_dir( null, false )['basedir'] . '/' . $relative;
	wp_mkdir_p( dirname( $path ) );
	copy( dirname( __DIR__ ) . '/fixtures/' . $fixture, $path );
	return $path;
}
function imported_ticket( string $ref ): array {
	global $wpdb;
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}sc_tickets WHERE source_ref = %s", $ref ) );
	ok( $id > 0, "ticket $ref imported" );
	return support_captain_get_ticket_v1( $id, true, true );
}

test( 'Fluent Support import: conversation, internal notes, files, GMT, no mails, idempotent', function () {
	global $wpdb;
	$p = $wpdb->prefix;
	// Schema from Fluent Support 2.5.1 database/Migrations (indexes left out).
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}fs_tickets ( `id` BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT, `customer_id` BIGINT(20) UNSIGNED NULL, `agent_id` BIGINT(20) UNSIGNED NULL, `mailbox_id` BIGINT(20) UNSIGNED NULL, `product_id` BIGINT(20) UNSIGNED NULL, `product_source` VARCHAR(192) NULL, `privacy` VARCHAR(100) DEFAULT 'private', `priority` VARCHAR(100) DEFAULT 'normal', `client_priority` VARCHAR(100) DEFAULT 'normal', `status` VARCHAR(100) DEFAULT 'new', `title` VARCHAR(192) NULL, `slug` VARCHAR(192) NULL, `hash` VARCHAR(192) NULL, `content_hash` VARCHAR(192) NULL, `message_id` VARCHAR(192) NULL, `source` VARCHAR(192) NULL, `content` LONGTEXT NULL, `secret_content` LONGTEXT NULL, `last_agent_response` TIMESTAMP NULL, `last_customer_response` TIMESTAMP NULL, `waiting_since` TIMESTAMP NULL, `response_count` INT(11) DEFAULT 0, `first_response_time` INT(11) NULL, `total_close_time` INT(11) NULL, `resolved_at` TIMESTAMP NULL, `closed_by` BIGINT(20) UNSIGNED NULL, `created_by` BIGINT(20) UNSIGNED NULL, `serial_number` BIGINT UNSIGNED NULL, `ticket_number` VARCHAR(192) NULL DEFAULT NULL, `created_at` TIMESTAMP NULL, `updated_at` TIMESTAMP NULL )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}fs_conversations ( `id` BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT, `serial` INT(11) UNSIGNED DEFAULT 1, `ticket_id` BIGINT(20) UNSIGNED NOT NULL, `person_id` BIGINT(20) UNSIGNED NOT NULL, `conversation_type` VARCHAR(100) DEFAULT 'response', `content` LONGTEXT NULL, `source` VARCHAR(100) DEFAULT 'web', `content_hash` VARCHAR(192) NULL, `message_id` VARCHAR(192) NULL, `is_important` ENUM('yes', 'no') DEFAULT 'no', `created_at` TIMESTAMP NULL, `updated_at` TIMESTAMP NULL )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}fs_persons ( `id` BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT, `first_name` VARCHAR(192) NULL, `last_name` VARCHAR(192) NULL, `email` VARCHAR(192) NULL, `title` VARCHAR(192) NULL, `avatar` VARCHAR(192) NULL, `person_type` VARCHAR(192) DEFAULT 'customer', `status` VARCHAR(192) DEFAULT 'active', `ip_address` VARCHAR(20) NULL, `last_ip_address` VARCHAR(20) NULL, `address_line_1` VARCHAR(192) NULL, `address_line_2` VARCHAR(192) NULL, `city` VARCHAR(192) NULL, `zip` VARCHAR(192) NULL, `state` VARCHAR(192) NULL, `country` VARCHAR(192) NULL, `note` LONGTEXT NULL, `hash` VARCHAR(192) NULL, `user_id` BIGINT(20) UNSIGNED NULL, `description` MEDIUMTEXT NULL, `remote_uid` BIGINT(20) UNSIGNED NULL, `last_response_at` TIMESTAMP NULL, `created_at` TIMESTAMP NULL, `updated_at` TIMESTAMP NULL )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}fs_attachments ( `id` BIGINT(20) UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT, `ticket_id` BIGINT(20) UNSIGNED NULL, `person_id` BIGINT(20) UNSIGNED NULL, `conversation_id` BIGINT(20) UNSIGNED NULL, `file_type` VARCHAR(100) NULL, `file_path` TEXT NULL, `full_url` TEXT NULL, `settings` TEXT NULL, `title` VARCHAR(192) NULL, `file_hash` VARCHAR(192) NULL, `driver` VARCHAR(100) DEFAULT 'local', `status` VARCHAR(100) NULL DEFAULT 'active', `file_size` VARCHAR(100) NULL, `created_at` TIMESTAMP NULL, `updated_at` TIMESTAMP NULL )" );

	$user  = make_user( 'subscriber' );
	$admin = make_user( 'administrator' );
	$wpdb->insert( "{$p}fs_persons", array( 'first_name' => 'Fiona', 'last_name' => 'Kunde', 'email' => 'fiona@example.com', 'person_type' => 'customer', 'user_id' => $user ) );
	$customer = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}fs_persons", array( 'first_name' => 'Anton', 'last_name' => 'Agent', 'email' => 'anton@example.com', 'person_type' => 'agent', 'user_id' => $admin ) );
	$agent = (int) $wpdb->insert_id;
	// Site-local times (Europe/Berlin, summer time = GMT+2).
	$wpdb->insert( "{$p}fs_tickets", array( 'customer_id' => $customer, 'agent_id' => $agent, 'priority' => 'critical', 'status' => 'closed', 'title' => 'Fluent Ticket', 'content' => '<p>Erste <b>Nachricht</b></p>', 'resolved_at' => '2024-06-02 12:00:00', 'created_at' => '2024-06-01 10:00:00', 'updated_at' => '2024-06-02 12:00:00' ) );
	$ticket = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}fs_conversations", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_type' => 'response', 'content' => '<p>Antwort vom Agenten</p>', 'created_at' => '2024-06-01 11:00:00' ) );
	$reply = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}fs_conversations", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_type' => 'note', 'content' => 'Nur intern', 'created_at' => '2024-06-01 11:30:00' ) );
	$wpdb->insert( "{$p}fs_conversations", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_type' => 'internal_info', 'content' => 'Anton assigned', 'created_at' => '2024-06-01 10:05:00' ) );
	$wpdb->insert( "{$p}fs_conversations", array( 'ticket_id' => $ticket, 'person_id' => $customer, 'conversation_type' => 'response', 'content' => 'Danke!', 'created_at' => '2024-06-02 09:00:00' ) );
	$wpdb->insert( "{$p}fs_attachments", array( 'ticket_id' => $ticket, 'person_id' => $customer, 'file_path' => import_file( 'pixel.png', 'fluent-support/ticket_' . $ticket . '/pixel.png' ), 'title' => 'pixel.png', 'driver' => 'local', 'status' => 'active' ) );
	$wpdb->insert( "{$p}fs_attachments", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_id' => $reply, 'file_path' => import_file( 'doc.pdf', 'fluent-support/ticket_' . $ticket . '/doc.pdf' ), 'title' => 'doc.pdf', 'driver' => 'local', 'status' => 'active' ) );
	$wpdb->insert( "{$p}fs_attachments", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_id' => $reply, 'file_path' => 'remote/file.pdf', 'title' => 'cloud.pdf', 'driver' => 'dropbox', 'status' => 'active' ) );
	// Cloud files with full_url (StorageDriverInterface::upload()): a public shared link and a private bucket.
	$wpdb->insert( "{$p}fs_attachments", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_id' => $reply, 'file_path' => 'tickets/shared.png', 'full_url' => 'https://dl.example.org/s/abc/shared.png?dl=1', 'title' => 'shared.png', 'driver' => 'dropbox', 'status' => 'active' ) );
	$wpdb->insert( "{$p}fs_attachments", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_id' => $reply, 'file_path' => 'tickets/private.pdf', 'full_url' => 'https://bucket.example.org/tickets/private.pdf', 'title' => 'private.pdf', 'driver' => 'amazon_s3', 'status' => 'active' ) );
	$wpdb->insert( "{$p}fs_attachments", array( 'ticket_id' => $ticket, 'person_id' => $agent, 'conversation_id' => $reply, 'file_path' => 'tickets/huge.pdf', 'full_url' => 'https://dl.example.org/s/def/huge.pdf', 'title' => 'huge.pdf', 'driver' => 'google_drive', 'status' => 'active' ) );
	$wpdb->insert( "{$p}fs_tickets", array( 'customer_id' => $customer, 'status' => 'active', 'title' => 'Zweites', 'content' => 'Hallo', 'created_at' => '2024-01-10 08:00:00' ) );
	$second = (int) $wpdb->insert_id;

	import_env( function () use ( $ticket, $second, $admin, $user ) {
		$source   = Plugin::instance()->get( \SupportCaptain\Import\FluentSupportSource::class );
		$requests = array();
		$fake     = static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = array( $url, $args );
			$fixtures   = dirname( __DIR__ ) . '/fixtures/';
			$answers    = array(
				'https://dl.example.org/s/abc/shared.png?dl=1' => array( 200, (string) file_get_contents( $fixtures . 'pixel.png' ) ),
				'https://bucket.example.org/tickets/private.pdf' => array( 403, 'AccessDenied' ),
				'https://dl.example.org/s/def/huge.pdf'        => array( 200, str_repeat( 'x', (int) $args['limit_response_size'] ) ),
			);
			[ $code, $body ] = $answers[ $url ] ?? array( 404, '' );
			if ( ! empty( $args['stream'] ) ) {
				// Like WP_Http: the body goes to the file, cut at limit_response_size.
				file_put_contents( $args['filename'], substr( $body, 0, (int) ( $args['limit_response_size'] ?: strlen( $body ) ) ) );
			}
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
		};
		add_filter( 'pre_http_request', $fake, 10, 3 );
		ok( $source->count() >= 2, 'count' );
		$run = $source->run_batch( $ticket - 1, 2 );
		remove_filter( 'pre_http_request', $fake, 10 );
		eq( 2, $run['imported'] );
		eq( 3, $run['files_skipped'], 'cloud file without URL, private and too large skipped' );
		eq( 1, $run['files_downloaded'], 'public cloud file downloaded' );
		eq( 3, $run['files_remote_skipped'], 'skipped cloud files counted apart' );
		eq( 3, count( $requests ), 'only files with a URL fetched' );
		ok( ! empty( $requests[0][1]['reject_unsafe_urls'] ), 'wp_safe_remote_get (no local or private hosts)' );
		eq( Plugin::instance()->get( Attachments::class )->max_bytes() + 1, $requests[0][1]['limit_response_size'], 'size limit of the attachment setting' );
		eq( 2, $source->run_batch( $ticket - 1, 2 )['skipped'], 'second run skips' );
		$t = imported_ticket( 'fluent_support:' . $ticket );
		eq( 'closed', $t['status'] );
		eq( 'high', $t['priority'] );
		eq( $user, $t['customer_user_id'] );
		eq( 'fiona@example.com', $t['customer_email'] );
		eq( 'Fiona Kunde', $t['customer_name'] );
		eq( $admin, $t['assignee_id'] );
		eq( '2024-06-01T08:00:00Z', $t['created_gmt'], 'local time converted to GMT' );
		eq( '2024-06-02T10:00:00Z', $t['closed_gmt'] );
		eq( 4, count( $t['messages'] ), 'activity log not imported' );
		eq( 'Erste Nachricht', $t['messages'][0]['body'] );
		eq( 'pixel.png', $t['messages'][0]['attachments'][0]['name'] ?? '' );
		eq( 'agent', $t['messages'][1]['author_type'] );
		eq( array( 'doc.pdf', 'shared.png' ), array_column( $t['messages'][1]['attachments'], 'name' ), 'local and downloaded file' );
		eq( array(), array_values( array_filter( glob( get_temp_dir() . 'support-captain-import*' ) ?: array() ) ), 'temporary files removed' );
		eq( true, $t['messages'][2]['is_internal'], 'note stays internal' );
		eq( 'customer', $t['messages'][3]['author_type'] );
		eq( 3, count( support_captain_get_ticket_v1( $t['id'], true )['messages'] ), 'note hidden from the conversation' );
		eq( 'closed', support_captain_get_ticket_meta_v1( $t['id'], 'import_status' ) );
		eq( 'critical', support_captain_get_ticket_meta_v1( $t['id'], 'import_priority' ) );
		eq( 'Anton Agent (anton@example.com)', support_captain_get_ticket_meta_v1( $t['id'], 'import_agent' ) );
		eq( 'in_progress', imported_ticket( 'fluent_support:' . $second )['status'] );
	} );
} );

test( 'SupportCandy import: threads, notes, agents, statuses, files, no mails, idempotent', function () {
	global $wpdb;
	$p = $wpdb->prefix;
	// Schema from SupportCandy 3.5.8 class-wpsc-installation.php.
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_tickets ( id BIGINT NOT NULL AUTO_INCREMENT, is_active INT(1) NOT NULL DEFAULT '1', customer BIGINT NOT NULL, subject TEXT NOT NULL, status INT NOT NULL, priority INT NOT NULL, category INT NOT NULL, assigned_agent TEXT NULL, date_created DATETIME NOT NULL, date_updated DATETIME NOT NULL, agent_created INT DEFAULT NULL, ip_address VARCHAR(50) DEFAULT NULL, source VARCHAR(50) DEFAULT NULL, browser VARCHAR(50) DEFAULT NULL, os VARCHAR(50) DEFAULT NULL, add_recipients TEXT NULL, prev_assignee TEXT NULL, date_closed DATETIME DEFAULT NULL, user_type VARCHAR(100) NOT NULL, last_reply_on DATETIME DEFAULT NULL, last_reply_by BIGINT NOT NULL, last_reply_source VARCHAR(50) DEFAULT NULL, auth_code VARCHAR(50) DEFAULT NULL, tags TINYTEXT NULL DEFAULT NULL, live_agents TINYTEXT NULL DEFAULT NULL, misc LONGTEXT NULL DEFAULT NULL, PRIMARY KEY (id) )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_customers ( id BIGINT NOT NULL AUTO_INCREMENT, user BIGINT NOT NULL, ticket_count INT NOT NULL DEFAULT '0', name VARCHAR(200) NOT NULL, email VARCHAR(200) NOT NULL, PRIMARY KEY (id) )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_threads ( id BIGINT NOT NULL AUTO_INCREMENT, ticket BIGINT NOT NULL, is_active INT(1) NOT NULL DEFAULT 1, customer BIGINT NULL DEFAULT NULL, type VARCHAR(50) NOT NULL, body LONGTEXT NOT NULL, attachments TEXT NULL DEFAULT NULL, ip_address VARCHAR(50) NULL DEFAULT NULL, source VARCHAR(50) NULL DEFAULT NULL, os VARCHAR(50) NULL DEFAULT NULL, browser VARCHAR(100) NULL DEFAULT NULL, seen DATETIME NULL DEFAULT NULL, date_created DATETIME NOT NULL, date_updated DATETIME NOT NULL, PRIMARY KEY (id) )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_statuses ( id BIGINT NOT NULL AUTO_INCREMENT, name VARCHAR(200) NOT NULL, color VARCHAR(50) NOT NULL, bg_color VARCHAR(50) NOT NULL, load_order INT NOT NULL DEFAULT 1, PRIMARY KEY (id) )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_priorities ( id BIGINT NOT NULL AUTO_INCREMENT, name VARCHAR(200) NOT NULL, color VARCHAR(50) NOT NULL, bg_color VARCHAR(50) NOT NULL, load_order INT NOT NULL DEFAULT 1, PRIMARY KEY (id) )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_attachments ( id BIGINT NOT NULL AUTO_INCREMENT, name VARCHAR(200) NOT NULL, file_path TEXT NOT NULL, is_image INT(1) NOT NULL DEFAULT 0, is_active INT(1) NOT NULL DEFAULT 0, is_uploaded INT(1) NOT NULL DEFAULT 0, date_created DATETIME NOT NULL, source VARCHAR(200) NOT NULL, source_id BIGINT NOT NULL DEFAULT 0, ticket_id BIGINT NOT NULL DEFAULT 0, customer_id BIGINT NOT NULL DEFAULT 0, uploaded_by VARCHAR(64) NOT NULL DEFAULT '', PRIMARY KEY (id) )" );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_agents ( id BIGINT NOT NULL AUTO_INCREMENT, user BIGINT NULL DEFAULT 0, customer BIGINT NULL DEFAULT 0, role INT NOT NULL DEFAULT 0, name VARCHAR(200) NOT NULL, workload INT NULL DEFAULT NULL, unresolved_count INT NULL DEFAULT NULL, is_agentgroup INT(1) NOT NULL DEFAULT 0, is_active INT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id) )" );
	// Default statuses (IDs 1–4) and priorities (IDs 1–3) of initial_setup() and the general settings.
	if ( ! $wpdb->get_var( "SELECT COUNT(*) FROM {$p}psmsc_statuses" ) ) {
		foreach ( array( 'Open', 'Awaiting customer reply', 'Awaiting agent reply', 'Closed' ) as $i => $name ) {
			$wpdb->insert( "{$p}psmsc_statuses", array( 'name' => $name, 'color' => '#000', 'bg_color' => '#fff', 'load_order' => $i + 1 ) );
		}
		foreach ( array( 'Low', 'Medium', 'High' ) as $i => $name ) {
			$wpdb->insert( "{$p}psmsc_priorities", array( 'name' => $name, 'color' => '#000', 'bg_color' => '#fff', 'load_order' => $i + 1 ) );
		}
	}
	update_option( 'wpsc-gs-general', array( 'ticket-status-after-customer-reply' => 3, 'ticket-status-after-agent-reply' => 2, 'close-ticket-status' => 4 ) );

	$user  = make_user( 'subscriber' );
	$admin = make_user( 'administrator' );
	$wpdb->insert( "{$p}psmsc_customers", array( 'user' => $user, 'name' => 'Clara Kundin', 'email' => 'clara@example.com' ) );
	$customer = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}psmsc_customers", array( 'user' => $admin, 'name' => 'Sven Support', 'email' => 'sven@example.com' ) );
	$agent_customer = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}psmsc_customers", array( 'user' => 0, 'name' => 'Gast', 'email' => 'gast@example.com' ) );
	$guest = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}psmsc_agents", array( 'user' => $admin, 'customer' => $agent_customer, 'role' => 1, 'name' => 'Sven Support', 'is_active' => 1 ) );
	$agent = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}psmsc_agents", array( 'user' => 0, 'customer' => 0, 'name' => 'Team Technik', 'is_agentgroup' => 1, 'is_active' => 1 ) );
	$group = (int) $wpdb->insert_id;

	$base = 'wpsc/2024/03/';
	import_file( 'pixel.png', $base . '1711000000_pixel.png' );
	$wpdb->insert( "{$p}psmsc_attachments", array( 'name' => 'pixel.png', 'file_path' => '/' . $base . '1711000000_pixel.png', 'is_image' => 1, 'is_active' => 1, 'date_created' => '2024-03-21 09:00:00', 'source' => 'report' ) );
	$file1 = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}psmsc_attachments", array( 'name' => 'missing.pdf', 'file_path' => '/' . $base . 'gone.pdf', 'is_active' => 1, 'date_created' => '2024-03-21 09:00:00', 'source' => 'reply' ) );
	$file2 = (int) $wpdb->insert_id;

	// Dates in GMT, as SupportCandy stores them.
	$wpdb->insert( "{$p}psmsc_tickets", array( 'customer' => $customer, 'subject' => 'Candy Ticket', 'status' => 2, 'priority' => 3, 'category' => 1, 'assigned_agent' => $group . '|' . $agent, 'date_created' => '2024-03-21 09:00:00', 'date_updated' => '2024-03-21 12:00:00', 'user_type' => 'registered', 'last_reply_by' => $agent_customer ) );
	$ticket = (int) $wpdb->insert_id;
	$thread = static function ( array $row ) use ( $wpdb, $p ) {
		$wpdb->insert( "{$p}psmsc_threads", $row + array( 'is_active' => 1, 'date_updated' => $row['date_created'] ) );
	};
	$thread( array( 'ticket' => $ticket, 'customer' => $customer, 'type' => 'report', 'body' => '<p>Mein Problem</p>', 'attachments' => (string) $file1, 'date_created' => '2024-03-21 09:00:00' ) );
	$thread( array( 'ticket' => $ticket, 'customer' => $agent_customer, 'type' => 'log', 'body' => '{"slug":"status"}', 'date_created' => '2024-03-21 09:30:00' ) );
	$thread( array( 'ticket' => $ticket, 'customer' => $agent_customer, 'type' => 'note', 'body' => 'Kunde ist VIP', 'date_created' => '2024-03-21 10:00:00' ) );
	$thread( array( 'ticket' => $ticket, 'customer' => $agent_customer, 'type' => 'reply', 'body' => 'Bitte neu starten', 'attachments' => (string) $file2, 'date_created' => '2024-03-21 11:00:00' ) );
	$thread( array( 'ticket' => $ticket, 'customer' => $customer, 'type' => 'reply', 'body' => 'gelöscht', 'is_active' => 0, 'date_created' => '2024-03-21 11:30:00' ) );
	$wpdb->insert( "{$p}psmsc_tickets", array( 'customer' => $guest, 'subject' => 'Gast-Ticket', 'status' => 4, 'priority' => 1, 'category' => 1, 'date_created' => '2024-03-22 09:00:00', 'date_updated' => '2024-03-23 09:00:00', 'date_closed' => '2024-03-23 09:00:00', 'user_type' => 'guest', 'last_reply_by' => $guest ) );
	$closed = (int) $wpdb->insert_id;
	$thread( array( 'ticket' => $closed, 'customer' => $guest, 'type' => 'report', 'body' => 'Frage', 'date_created' => '2024-03-22 09:00:00' ) );
	$wpdb->insert( "{$p}psmsc_tickets", array( 'is_active' => 0, 'customer' => $guest, 'subject' => 'Gelöscht', 'status' => 1, 'priority' => 1, 'category' => 1, 'date_created' => '2024-03-22 10:00:00', 'date_updated' => '2024-03-22 10:00:00', 'user_type' => 'guest', 'last_reply_by' => $guest ) );
	$deleted = (int) $wpdb->insert_id;
	// Archived tickets: SupportCandy creates both tables with CREATE TABLE … LIKE the live tables (same
	// columns, here written out for SQLite) and moves ticket and threads with INSERT … SELECT * (ID kept).
	$wpdb->query( str_replace( "{$p}psmsc_tickets (", "{$p}psmsc_archived_tickets (", "CREATE TABLE IF NOT EXISTS {$p}psmsc_tickets ( id BIGINT NOT NULL AUTO_INCREMENT, is_active INT(1) NOT NULL DEFAULT '1', customer BIGINT NOT NULL, subject TEXT NOT NULL, status INT NOT NULL, priority INT NOT NULL, category INT NOT NULL, assigned_agent TEXT NULL, date_created DATETIME NOT NULL, date_updated DATETIME NOT NULL, agent_created INT DEFAULT NULL, ip_address VARCHAR(50) DEFAULT NULL, source VARCHAR(50) DEFAULT NULL, browser VARCHAR(50) DEFAULT NULL, os VARCHAR(50) DEFAULT NULL, add_recipients TEXT NULL, prev_assignee TEXT NULL, date_closed DATETIME DEFAULT NULL, user_type VARCHAR(100) NOT NULL, last_reply_on DATETIME DEFAULT NULL, last_reply_by BIGINT NOT NULL, last_reply_source VARCHAR(50) DEFAULT NULL, auth_code VARCHAR(50) DEFAULT NULL, tags TINYTEXT NULL DEFAULT NULL, live_agents TINYTEXT NULL DEFAULT NULL, misc LONGTEXT NULL DEFAULT NULL, PRIMARY KEY (id) )" ) );
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}psmsc_archived_threads ( id BIGINT NOT NULL AUTO_INCREMENT, ticket BIGINT NOT NULL, is_active INT(1) NOT NULL DEFAULT 1, customer BIGINT NULL DEFAULT NULL, type VARCHAR(50) NOT NULL, body LONGTEXT NOT NULL, attachments TEXT NULL DEFAULT NULL, ip_address VARCHAR(50) NULL DEFAULT NULL, source VARCHAR(50) NULL DEFAULT NULL, os VARCHAR(50) NULL DEFAULT NULL, browser VARCHAR(100) NULL DEFAULT NULL, seen DATETIME NULL DEFAULT NULL, date_created DATETIME NOT NULL, date_updated DATETIME NOT NULL, PRIMARY KEY (id) )" );
	$wpdb->insert( "{$p}psmsc_tickets", array( 'customer' => $customer, 'subject' => 'Archiviert', 'status' => 4, 'priority' => 2, 'category' => 1, 'assigned_agent' => (string) $agent, 'date_created' => '2023-11-02 08:00:00', 'date_updated' => '2023-11-05 08:00:00', 'date_closed' => '2023-11-05 08:00:00', 'user_type' => 'registered', 'last_reply_by' => $agent_customer ) );
	$archived = (int) $wpdb->insert_id;
	$thread( array( 'ticket' => $archived, 'customer' => $customer, 'type' => 'report', 'body' => 'Alte Frage', 'date_created' => '2023-11-02 08:00:00' ) );
	$thread( array( 'ticket' => $archived, 'customer' => $agent_customer, 'type' => 'reply', 'body' => 'Alte Antwort', 'date_created' => '2023-11-03 08:00:00' ) );
	$thread( array( 'ticket' => $archived, 'customer' => $agent_customer, 'type' => 'note', 'body' => 'Alte Notiz', 'date_created' => '2023-11-03 09:00:00' ) );
	// As WPSC_Archive_Ticket::set_archive_ticket(): copy, then delete from the live tables.
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$p}psmsc_archived_tickets SELECT * FROM {$p}psmsc_tickets WHERE id = %d", $archived ) );
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$p}psmsc_archived_threads SELECT * FROM {$p}psmsc_threads WHERE ticket = %d", $archived ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}psmsc_threads WHERE ticket = %d", $archived ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}psmsc_tickets WHERE id = %d", $archived ) );
	$wpdb->insert( "{$p}psmsc_archived_tickets", array( 'id' => $archived + 1, 'is_active' => 0, 'customer' => $guest, 'subject' => 'Archiviert und gelöscht', 'status' => 4, 'priority' => 1, 'category' => 1, 'date_created' => '2023-11-02 08:00:00', 'date_updated' => '2023-11-02 08:00:00', 'user_type' => 'guest', 'last_reply_by' => $guest ) );
	$deleted_archived = $archived + 1;

	import_env( function () use ( $ticket, $closed, $deleted, $archived, $deleted_archived, $admin, $user ) {
		global $wpdb;
		$source = Plugin::instance()->get( \SupportCaptain\Import\SupportCandySource::class );
		ok( $source->count() >= 3, 'count includes archived tickets' );
		$run = $source->run_batch( $ticket - 1, 10 );
		eq( 3, $run['imported'], 'deleted tickets left out, archived ticket imported' );
		eq( 1, $run['files_skipped'], 'missing file skipped' );
		ok( $run['done'], 'done' );
		eq( 3, $source->run_batch( $ticket - 1, 10 )['skipped'], 'second run skips' );
		$a = imported_ticket( 'supportcandy:' . $archived );
		eq( 'Archiviert', $a['subject'] );
		eq( 'closed', $a['status'] );
		eq( $admin, $a['assignee_id'] );
		eq( '2023-11-05T08:00:00Z', $a['closed_gmt'] );
		eq( array( 'Alte Frage', 'Alte Antwort', 'Alte Notiz' ), array_column( $a['messages'], 'body' ), 'threads from the archive table' );
		eq( true, $a['messages'][2]['is_internal'] );
		eq( '1', support_captain_get_ticket_meta_v1( $a['id'], 'import_archived' ) );
		eq( '', (string) support_captain_get_ticket_meta_v1( imported_ticket( 'supportcandy:' . $ticket )['id'], 'import_archived' ), 'live tickets are not marked' );
		eq( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sc_tickets WHERE source_ref = %s", 'supportcandy:' . $deleted_archived ) ) );
		$t = imported_ticket( 'supportcandy:' . $ticket );
		eq( 'in_progress', $t['status'], 'awaiting customer reply' );
		eq( 'high', $t['priority'] );
		eq( $user, $t['customer_user_id'] );
		eq( 'Clara Kundin', $t['customer_name'] );
		eq( $admin, $t['assignee_id'], 'agent group skipped' );
		eq( 'Team Technik, Sven Support', support_captain_get_ticket_meta_v1( $t['id'], 'import_agent' ) );
		eq( 'Awaiting customer reply', support_captain_get_ticket_meta_v1( $t['id'], 'import_status' ) );
		eq( '2024-03-21T09:00:00Z', $t['created_gmt'], 'GMT kept' );
		eq( 3, count( $t['messages'] ), 'log and deleted thread left out' );
		eq( 'Mein Problem', $t['messages'][0]['body'] );
		eq( 1, count( $t['messages'][0]['attachments'] ) );
		eq( true, $t['messages'][1]['is_internal'] );
		eq( 'agent', $t['messages'][1]['author_type'] );
		eq( 'agent', $t['messages'][2]['author_type'] );
		eq( 'Sven Support', $t['messages'][2]['author_name'] );
		$c = imported_ticket( 'supportcandy:' . $closed );
		eq( 'closed', $c['status'] );
		eq( 'low', $c['priority'] );
		eq( null, $c['customer_user_id'] );
		eq( 'gast@example.com', $c['customer_email'] );
		eq( '2024-03-23T09:00:00Z', $c['closed_gmt'] );
		eq( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}sc_tickets WHERE source_ref = %s", 'supportcandy:' . $deleted ) ) );
	} );
} );

test( 'KB Support import: replies, notes, customer table, files, no mails, idempotent', function () {
	global $wpdb;
	$p = $wpdb->prefix;
	// Customer table from KB Support 1.7.4 includes/customers/class-kbs-db-customers.php.
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$p}kbs_customers ( id bigint(20) NOT NULL AUTO_INCREMENT, user_id bigint(20) NOT NULL, email varchar(50) NOT NULL, name mediumtext NOT NULL, company_id bigint(20) NOT NULL, ticket_count bigint(20) NOT NULL, ticket_ids longtext NOT NULL, notes longtext NOT NULL, date_created datetime NOT NULL, PRIMARY KEY  (id), UNIQUE KEY email (email), KEY user (user_id), KEY company_id (company_id) )" );
	$user  = make_user( 'subscriber' );
	$admin = make_user( 'administrator' );
	$mail  = 'kerstin-' . wp_rand() . '@example.com';
	$wpdb->insert( "{$p}kbs_customers", array( 'user_id' => $user, 'email' => $mail, 'name' => 'Kerstin Kundin', 'company_id' => 0, 'ticket_count' => 1, 'ticket_ids' => '', 'notes' => '', 'date_created' => '2024-02-01 10:00:00' ) );
	$customer = (int) $wpdb->insert_id;

	$ticket = wp_insert_post( array( 'post_type' => 'kbs_ticket', 'post_title' => 'KBS Ticket', 'post_content' => '<p>Geht nicht</p>', 'post_status' => 'open', 'post_author' => $user, 'post_date' => '2024-02-01 11:00:00', 'post_date_gmt' => '2024-02-01 10:00:00' ) );
	update_post_meta( $ticket, '_kbs_ticket_customer_id', $customer );
	update_post_meta( $ticket, '_kbs_ticket_user_email', $mail );
	update_post_meta( $ticket, '_kbs_ticket_agent_id', $admin );
	$att = wp_insert_attachment( array( 'post_title' => 'pixel', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), import_file( 'pixel.png', 'kbs/2024/02/pixel.png' ), $ticket );
	ok( $att > 0, 'attachment' );
	wp_insert_post( array( 'post_type' => 'kbs_ticket_reply', 'post_parent' => $ticket, 'post_content' => 'Bitte Cache leeren', 'post_status' => 'publish', 'post_author' => $admin, 'post_date' => '2024-02-01 13:00:00', 'post_date_gmt' => '2024-02-01 12:00:00', 'meta_input' => array( '_kbs_reply_agent_id' => $admin ) ) );
	wp_insert_post( array( 'post_type' => 'kbs_ticket_reply', 'post_parent' => $ticket, 'post_content' => 'Hat geklappt', 'post_status' => 'publish', 'post_author' => $user, 'post_date' => '2024-02-01 14:00:00', 'post_date_gmt' => '2024-02-01 13:00:00', 'meta_input' => array( '_kbs_reply_customer_id' => $customer ) ) );
	wp_insert_post( array( 'post_type' => 'kbs_ticket_reply', 'post_parent' => $ticket, 'post_content' => 'Super', 'post_status' => 'publish', 'post_author' => $admin, 'post_date' => '2024-02-01 15:00:00', 'post_date_gmt' => '2024-02-01 14:00:00', 'meta_input' => array( '_kbs_reply_agent_id' => $admin ) ) );
	$wpdb->insert( $wpdb->comments, array( 'comment_post_ID' => $ticket, 'comment_content' => 'Interne Notiz', 'user_id' => $admin, 'comment_date' => '2024-02-01 12:30:00', 'comment_date_gmt' => '2024-02-01 11:30:00', 'comment_approved' => '1', 'comment_type' => 'kbs_ticket_note' ) );
	$wpdb->insert( $wpdb->comments, array( 'comment_post_ID' => $ticket, 'comment_content' => 'Ticket re-opened.', 'user_id' => 0, 'comment_date' => '2024-02-01 12:40:00', 'comment_date_gmt' => '2024-02-01 11:40:00', 'comment_approved' => '1', 'comment_type' => 'kbs_ticket_note' ) );
	$closed = wp_insert_post( array( 'post_type' => 'kbs_ticket', 'post_title' => 'Erledigt', 'post_content' => 'Frage', 'post_status' => 'closed', 'post_date' => '2024-02-03 10:00:00', 'post_date_gmt' => '2024-02-03 09:00:00' ) );
	update_post_meta( $closed, '_kbs_ticket_user_email', 'guest-kbs@example.com' );
	update_post_meta( $closed, '_ticket_data', array( 'user_info' => array( 'first_name' => 'Gerd', 'last_name' => 'Gast', 'email' => 'guest-kbs@example.com' ) ) );
	update_post_meta( $closed, '_kbs_ticket_closed_date', '2024-02-04 10:00:00' );
	wp_insert_post( array( 'post_type' => 'kbs_ticket', 'post_title' => 'Papierkorb', 'post_content' => 'x', 'post_status' => 'trash' ) );

	import_env( function () use ( $ticket, $closed, $admin, $user, $mail ) {
		$source = Plugin::instance()->get( \SupportCaptain\Import\KbSupportSource::class );
		ok( $source->count() >= 2, 'count' );
		$run = $source->run_batch( $ticket - 1, 50 );
		eq( 2, $run['imported'], 'trash left out' );
		eq( 0, $run['files_skipped'] );
		eq( 2, $source->run_batch( $ticket - 1, 50 )['skipped'], 'second run skips' );
		$t = imported_ticket( 'kb_support:' . $ticket );
		eq( 'in_progress', $t['status'], 'open and answered by an agent' );
		eq( 'normal', $t['priority'] );
		eq( $user, $t['customer_user_id'] );
		eq( $mail, $t['customer_email'] );
		eq( 'Kerstin Kundin', $t['customer_name'] );
		eq( $admin, $t['assignee_id'] );
		eq( '2024-02-01T10:00:00Z', $t['created_gmt'] );
		eq( 6, count( $t['messages'] ) );
		eq( 'Geht nicht', $t['messages'][0]['body'] );
		eq( 'pixel.png', $t['messages'][0]['attachments'][0]['name'] ?? '' );
		eq( array( true, true ), array( $t['messages'][1]['is_internal'], $t['messages'][2]['is_internal'] ), 'notes internal' );
		eq( 'system', $t['messages'][2]['author_type'], 'note of KB Support itself' );
		eq( array( 'agent', 'customer', 'agent' ), array( $t['messages'][3]['author_type'], $t['messages'][4]['author_type'], $t['messages'][5]['author_type'] ) );
		eq( 'open', support_captain_get_ticket_meta_v1( $t['id'], 'import_status' ) );
		$c = imported_ticket( 'kb_support:' . $closed );
		eq( 'closed', $c['status'] );
		eq( 'Gerd Gast', $c['customer_name'] );
		eq( 'guest-kbs@example.com', $c['customer_email'] );
		eq( '2024-02-04T09:00:00Z', $c['closed_gmt'], 'local closing date converted' );
	} );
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
use SupportCaptain\Mail\ImapClient;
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

test( 'Pro hooks: update ticket, assignment event, query scope, agent access, saved reply groups', function () use ( $svc ) {
	$agent  = make_user( 'support_captain_agent' );
	$other  = make_user( 'support_captain_agent' );
	$events = array();
	$log    = static function ( int $id, ?int $old, ?int $new, ?int $actor ) use ( &$events ): void {
		$events[] = array( $id, $old, $new, $actor );
	};
	add_action( 'support_captain_ticket_assigned_v1', $log, 10, 4 );
	$a  = support_captain_create_ticket_v1( array( 'subject' => 'Scope A', 'message' => 'M', 'email' => 'scope-a@example.org' ) );
	$b  = support_captain_create_ticket_v1( array( 'subject' => 'Scope B', 'message' => 'M', 'email' => 'scope-b@example.org' ) );
	$c  = support_captain_create_ticket_v1( array( 'subject' => 'Scope C', 'message' => 'M', 'email' => 'scope-c@example.org' ) );
	$ia = $a['ticket']['id'];
	$ib = $b['ticket']['id'];
	$ic = $c['ticket']['id'];
	ok( true === support_captain_update_ticket_v1( $ia, array( 'assignee_id' => $agent, 'priority' => 'high' ), 1 ), 'assign' );
	ok( true === support_captain_update_ticket_v1( $ib, array( 'department' => 'billing' ) ), 'department' );
	ok( is_wp_error( support_captain_update_ticket_v1( $ia, array( 'assignee_id' => make_user( 'subscriber' ) ) ) ), 'customers cannot be assignees' );
	ok( is_wp_error( support_captain_update_ticket_v1( $ia, array( 'priority' => 'nope' ) ) ), 'unknown priority' );
	$t = support_captain_get_ticket_v1( $ia );
	eq( $agent, $t['assignee_id'] );
	eq( 'high', $t['priority'] );
	eq( 'billing', support_captain_get_ticket_v1( $ib )['department'] );
	eq( array( array( $ia, null, $agent, 1 ) ), $events, 'one assignment event' );
	ok( true === support_captain_update_ticket_v1( $ia, array( 'assignee_id' => null ) ) );
	eq( null, support_captain_get_ticket_v1( $ia )['assignee_id'], 'unassigned' );
	support_captain_update_ticket_v1( $ia, array( 'assignee_id' => $agent ) );
	remove_action( 'support_captain_ticket_assigned_v1', $log, 10 );

	$repo = Plugin::instance()->get( \SupportCaptain\Tickets\TicketRepository::class );
	$ids  = static fn( array $args ): array => array_values( array_intersect( array( $ia, $ib, $ic ), array_map( 'intval', array_column( $repo->query( $args + array( 'per_page' => 200 ) )['items'], 'id' ) ) ) );
	eq( array( $ib ), $ids( array( 'department' => 'billing' ) ) );
	eq( array( $ib, $ic ), $ids( array( 'unassigned' => true ) ) );
	eq( array( $ia, $ic ), $ids( array( 'department' => '' ) ), 'without department' );
	eq( array( $ia ), $ids( array( 'scope' => array( 'assignee_id' => $agent ) ) ) );
	eq( array( $ia, $ib ), $ids( array( 'scope' => array( 'assignee_id' => $agent, 'departments' => array( 'billing' ) ) ) ) );
	eq( array( $ia, $ic ), $ids( array( 'scope' => array( 'assignee_id' => $agent, 'unassigned' => true ) ) ) );

	$deny = static fn( bool $can, int $id, int $user ): bool => $can && ( $user !== $other || $id !== $ia );
	add_filter( 'support_captain_agent_can_view_ticket_v1', $deny, 10, 3 );
	ok( support_captain_user_can_handle_ticket_v1( $ia, $agent ), 'assignee may' );
	ok( ! support_captain_user_can_handle_ticket_v1( $ia, $other ), 'filter denies' );
	ok( ! support_captain_user_can_handle_ticket_v1( $ia, make_user( 'subscriber' ) ), 'customers are no agents' );
	wp_set_current_user( $other );
	eq( 403, rest_do_request( new WP_REST_Request( 'GET', "/support-captain/v1/tickets/$ia" ) )->get_status(), 'REST view denied' );
	$req = new WP_REST_Request( 'POST', "/support-captain/v1/tickets/$ia/status" );
	$req->set_param( 'status', 'closed' );
	eq( 403, rest_do_request( $req )->get_status(), 'REST status denied' );
	eq( 200, rest_do_request( new WP_REST_Request( 'GET', "/support-captain/v1/tickets/$ib" ) )->get_status(), 'other tickets stay' );
	remove_filter( 'support_captain_agent_can_view_ticket_v1', $deny, 10 );

	$scope = static fn( array $args ): array => $args + array( 'scope' => array( 'assignee_id' => $other ) );
	add_filter( 'support_captain_admin_ticket_query_v1', $scope );
	$list = rest_do_request( new WP_REST_Request( 'GET', '/support-captain/v1/tickets' ) )->get_data();
	remove_filter( 'support_captain_admin_ticket_query_v1', $scope );
	eq( array(), array_values( array_intersect( array( $ia, $ib, $ic ), array_column( $list, 'id' ) ) ), 'REST list follows the agent query filter' );
	wp_set_current_user( 0 );

	wp_set_current_user( make_user( 'administrator' ) );
	$r1    = wp_insert_post( array( 'post_type' => 'sc_saved_reply', 'post_title' => 'Grouped one', 'post_content' => 'One', 'post_status' => 'publish' ) );
	$group = static function ( array $replies ) use ( $r1 ): array {
		foreach ( $replies as &$reply ) {
			$reply['group'] = $r1 === $reply['id'] ? 'Billing' : '';
		}
		return $replies;
	};
	add_filter( 'support_captain_saved_replies_v1', $group );
	ob_start();
	Plugin::instance()->get( \SupportCaptain\Tickets\SavedReplies::class )->picker( array( 'id' => $ia, 'customer_name' => 'X' ) );
	$html = (string) ob_get_clean();
	remove_filter( 'support_captain_saved_replies_v1', $group );
	ok( str_contains( $html, '<optgroup label="Billing"><option value="' . $r1 . '"' ), 'group rendered: ' . $html );
	eq( substr_count( $html, '<optgroup' ), substr_count( $html, '</optgroup>' ), 'groups closed' );
} );

test( 'counters of the admin follow support_captain_ticket_count_args_v1 (dashboard, menu, list)', function () {
	foreach ( array( 'template', 'plugin', 'screen', 'class-wp-screen', 'class-wp-list-table' ) as $admin_file ) {
		require_once ABSPATH . 'wp-admin/includes/' . $admin_file . '.php';
	}
	$agent = make_user( 'support_captain_agent' );
	$mine  = support_captain_create_ticket_v1( array( 'subject' => 'Count mine', 'message' => 'M', 'email' => 'count-mine@example.org' ) )['ticket']['id'];
	$other = support_captain_create_ticket_v1( array( 'subject' => 'Count other', 'message' => 'M', 'email' => 'count-other@example.org' ) )['ticket']['id'];
	support_captain_update_ticket_v1( $mine, array( 'assignee_id' => $agent ) );
	support_captain_update_ticket_v1( $other, array( 'assignee_id' => make_user( 'support_captain_agent' ) ) );
	$repo = Plugin::instance()->get( \SupportCaptain\Tickets\TicketRepository::class );
	$open = static fn( array $counts ): int => array_sum( array_intersect_key( $counts, array_flip( \SupportCaptain\Tickets\TicketStatus::keys_for_base( 'open' ) ) ) );
	$all  = $open( $repo->count_by_status() );
	ok( $all >= 2, 'both tickets counted without filter' );

	$seen  = array();
	$scope = static function ( array $args, string $context, int $user_id ) use ( &$seen, $agent ): array {
		$seen[] = array( $context, $user_id );
		return $user_id === $agent ? $args + array( 'scope' => array( 'assignee_id' => $agent ) ) : $args;
	};
	add_filter( 'support_captain_ticket_count_args_v1', $scope, 10, 3 );
	wp_set_current_user( $agent );
	eq( 1, $open( \SupportCaptain\Admin\TicketCounts::by_status( $repo, 'dashboard' ) ), 'dashboard counts only the scope' );

	$query = static fn( array $args ): array => $args + array( 'scope' => array( 'assignee_id' => $agent ) );
	add_filter( 'support_captain_admin_ticket_query_v1', $query );
	ob_start();
	Plugin::instance()->get( \SupportCaptain\Admin\DashboardPage::class )->render();
	$html = (string) ob_get_clean();
	remove_filter( 'support_captain_admin_ticket_query_v1', $query );
	eq( '1', preg_match( '#sc-card--open"[^>]*>\s*<span class="sc-card__value">([0-9.,]+)<#', $html, $m ) ? $m[1] : '', 'open card counts the scope' );
	ok( ! str_contains( $html, 'Count other' ), 'latest activity follows the agent query filter' );

	global $submenu, $menu;
	$submenu = array();
	$menu    = array();
	wp_cache_flush();
	Plugin::instance()->get( \SupportCaptain\Admin\Menu::class )->build();
	$label = (string) ( $submenu['support-captain'][1][0] ?? '' );
	ok( str_contains( $label, '<span class="pending-count">1</span>' ), 'menu badge counts the scope: ' . $label );

	$_GET  = array( 'page' => 'support-captain-tickets', 'status' => 'all' );
	$table = new \SupportCaptain\Admin\TicketsListTable( $repo );
	$table->prepare_items();
	$_GET   = array();
	$counts = ( new ReflectionProperty( $table, 'counts' ) )->getValue( $table );
	eq( 1, array_sum( $counts ), 'status filters of the list count only the scope' );
	eq( array( 'dashboard', 'menu', 'list' ), array_values( array_unique( array_column( array_filter( $seen, static fn( $s ) => $s[1] === $agent ), 0 ) ) ), 'all three places ask the filter for the current agent' );

	wp_set_current_user( make_user( 'administrator' ) );
	wp_cache_flush();
	eq( $all, $open( \SupportCaptain\Admin\TicketCounts::by_status( $repo, 'menu' ) ), 'others still count everything' );
	remove_filter( 'support_captain_ticket_count_args_v1', $scope, 10 );
} );

test( 'mail: XOAUTH2 login, extra mailboxes and the mailbox in routing and meta', function () {
	reset_mail_limits();
	ok( 'dXNlcj1hQGIuYwFhdXRoPUJlYXJlciB0b2sBAQ==' === ImapClient::xoauth2( 'a@b.c', 'tok' ), 'XOAUTH2 initial response (RFC format)' );
	$dir   = get_temp_dir() . 'sc-xoauth-' . wp_generate_password( 6, false );
	$state = $dir . '/state.json';
	wp_mkdir_p( $dir . '/box' );
	file_put_contents( $dir . '/box/01.eml', "Message-ID: <xoauth-" . wp_generate_password( 8, false ) . "@example.org>\r\nFrom: Olga <olga@example.org>\r\nSubject: Billing question\r\n\r\nHello from OAuth." );
	$port = 0;
	for ( $i = 0; $i < 20 && ! $port; $i++ ) {
		$try  = wp_rand( 30000, 39999 );
		$sock = @stream_socket_server( "tcp://127.0.0.1:$try" );
		if ( $sock ) {
			fclose( $sock );
			$port = $try;
		}
	}
	$proc = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/support/fake-imap-server.php', (string) $port, $dir . '/box', $state, 'ya29.token-1' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	ok( 'ready' === trim( (string) fgets( $pipes[1] ) ), 'fake server started' );
	$box     = array( 'id' => 'billing', 'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'user' => 'support@example.com', 'password' => 'ya29.token-1', 'auth' => 'xoauth2', 'folder' => 'INBOX', 'after' => 'seen', 'address' => 'billing@example.com' );
	$boxes   = static fn( $list ) => array_merge( (array) $list, array( 'billing' => $box ) );
	$inputs  = array();
	$routing = static function ( $routing, $input ) use ( &$inputs ) {
		$inputs[] = $input;
		if ( 'billing' === ( $input['mailbox'] ?? '' ) ) {
			$routing['priority']   = 'high';
			$routing['department'] = 'billing';
		}
		return $routing;
	};
	add_filter( 'support_captain_mailboxes_v1', $boxes );
	add_filter( 'support_captain_ticket_routing_v1', $routing, 10, 2 );
	try {
		$wrong = support_captain_imap_transport_v1( array_merge( $box, array( 'password' => 'expired' ) ) );
		$res   = $wrong->open();
		ok( is_wp_error( $res ) && 'mail_login' === $res->get_error_code(), 'wrong token: error challenge answered, login refused' );
		$client = support_captain_imap_transport_v1( $box );
		ok( true === $client->open(), 'token accepted' );
		eq( array( 1 ), $client->unseen( 10 ) );
		$client->close();

		$inbox = Plugin::instance()->get( Inbox::class );
		ok( isset( $inbox->mailboxes()['billing'] ), 'extra mailbox from the filter' );
		$stats = $inbox->run();
		eq( array(), $stats['errors'] );
		eq( 1, $stats['created'] );
		$s = json_decode( (string) file_get_contents( $state ), true );
		eq( array( array( 'user' => 'support@example.com', 'token_ok' => false ), array( 'user' => 'support@example.com', 'token_ok' => true ), array( 'user' => 'support@example.com', 'token_ok' => true ) ), $s['xoauth2'] );
		ok( array() === preg_grep( '/ya29/', $s['log'] ), 'token not logged' );
		$mail_inputs = array_values( array_filter( $inputs, static fn( $in ) => 'email' === ( $in['source'] ?? '' ) ) );
		eq( 'billing', $mail_inputs[0]['mailbox'] ?? '', 'mailbox ID in the routing input' );
		global $wpdb;
		$id     = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}sc_tickets WHERE customer_email = 'olga@example.org' ORDER BY id DESC LIMIT 1" );
		$ticket = support_captain_get_ticket_v1( $id );
		eq( 'high', $ticket['priority'] );
		eq( 'billing', $ticket['department'] );
		eq( 'billing', support_captain_get_ticket_meta_v1( $id, 'mail_mailbox' ) );
	} finally {
		remove_filter( 'support_captain_mailboxes_v1', $boxes );
		remove_filter( 'support_captain_ticket_routing_v1', $routing, 10 );
		proc_terminate( $proc );
		proc_close( $proc );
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
