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

reset_rate_limits();
restore_error_handler();
if ( array() !== $notices ) {
	$failures[] = 'PHP notices/warnings in plugin code: ' . implode( ' | ', array_unique( $notices ) );
	echo "  ✗ PHP notices/warnings\n      " . implode( "\n      ", array_unique( $notices ) ) . "\n";
}
printf( "\n%d passed, %d failed\n", $passed, count( $failures ) );
exit( array() === $failures ? 0 : 1 );
