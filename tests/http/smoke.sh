#!/usr/bin/env bash
# HTTP smoke test: real requests against the site from bin/test-env.sh (portal form with upload,
# post/redirect/get, magic link, file download, spam trap, knowledge base pages, REST).
#
#   tests/http/smoke.sh /tmp/sc-wp            # serves on http://localhost:8899 (PORT=…)
set -uo pipefail

DIR="${1:?usage: tests/http/smoke.sh <directory>}"
PORT="${PORT:-8899}"
BASE="http://localhost:$PORT"
FIX="$(cd "$(dirname "$0")/../fixtures" && pwd)"
WORK="$(mktemp -d)"
FAILED=0
pass() { echo "  ✓ $1"; }
fail() { echo "  ✗ $1"; FAILED=1; }
check() { if eval "$2"; then pass "$1"; else fail "$1"; fi; }

cat > "$DIR/router.php" <<'PHP'
<?php
$f = __DIR__ . '/core' . parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( is_file( $f ) && ! str_ends_with( $f, '.php' ) ) { return false; }
if ( is_file( $f ) ) { require $f; return; }
$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__ . '/core/index.php';
PHP

cat > "$DIR/smoke-setup.php" <<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/core/wp-load.php';
$page = get_page_by_path( 'support' );
$id   = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_name' => 'support', 'post_title' => 'Support', 'post_content' => '[support_captain_portal]', 'post_status' => 'publish' ) );
\SupportCaptain\Settings\Settings::update( array( 'portal_page_id' => $id ), array( 'portal_page_id' ) );
if ( ! get_page_by_path( 'smoke-artikel', OBJECT, 'captain_kb' ) ) {
	$term = wp_insert_term( 'Konto', 'captain_kb_category' );
	$art  = wp_insert_post( array( 'post_type' => 'captain_kb', 'post_name' => 'smoke-artikel', 'post_title' => 'Smoke Artikel', 'post_content' => 'Inhalt', 'post_status' => 'publish' ) );
	if ( ! is_wp_error( $term ) ) { wp_set_object_terms( $art, (int) $term['term_id'], 'captain_kb_category' ); }
}
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%support_captain_rl_%'" );
flush_rewrite_rules( false );
echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}sc_tickets" );
PHP
COUNT_BEFORE=$(php "$DIR/smoke-setup.php")

(cd "$DIR/core" && exec php -S "localhost:$PORT" -t . ../router.php >"$WORK/server.log" 2>&1) &
SERVER=$!
trap 'kill $SERVER 2>/dev/null; rm -rf "$WORK"' EXIT
for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/" && break; sleep 0.1; done

echo "Support Captain HTTP smoke test ($BASE)"
code() { curl -s -o "$WORK/body" -D "$WORK/head" -w '%{http_code}' "$@"; }

check 'knowledge base archive' '[ "$(code "$BASE/knowledgebase/")" = 200 ] && grep -q "sc-kb--archive" "$WORK/body"'
check 'article with JSON-LD' '[ "$(code "$BASE/knowledgebase/smoke-artikel/")" = 200 ] && grep -q "\"TechArticle\"" "$WORK/body"'
check 'category page' '[ "$(code "$BASE/knowledgebase/category/konto/")" = 200 ] && grep -q "sc-kb--category" "$WORK/body"'
check 'REST search' '[ "$(code "$BASE/wp-json/support-captain/v1/kb/search?q=Smoke")" = 200 ] && grep -q "Smoke Artikel" "$WORK/body"'

form() {
	curl -s -c "$WORK/jar" -b "$WORK/jar" "$BASE/support/?sc_view=new" -o "$WORK/form"
	NONCE=$(grep -o '_sc_nonce" value="[^"]*' "$WORK/form" | head -1 | cut -d'"' -f3)
}
form
check 'portal form is private (no-store)' 'grep -qi "cache-control:.*no-store" <(curl -s -D - -o /dev/null "$BASE/support/?sc_view=new")'
STATUS=$(code -b "$WORK/jar" -F sc_action=create -F "_sc_nonce=$NONCE" -F "sc_ts=$(( $(date +%s) - 10 ))" -F sc_website= \
	-F sc_email=smoke@example.com -F sc_name=Smoke -F "sc_subject=Smoke Ticket" -F sc_message=Hallo \
	-F "sc_files[]=@$FIX/pixel.png" "$BASE/support/?sc_view=new")
LOCATION=$(grep -i '^location:' "$WORK/head" | cut -d' ' -f2 | tr -d '\r')
check 'guest ticket: 303 to the magic link' '[ "$STATUS" = 303 ] && [[ "$LOCATION" == *sc_key=* ]]'
check 'ticket page shows the conversation' '[ "$(code "$LOCATION")" = 200 ] && grep -q "Smoke Ticket" "$WORK/body" && grep -q "same-origin" "$WORK/body"'
FILE_URL=$(grep -o 'href="[^"]*sc_file=[^"]*"' "$WORK/body" | head -1 | cut -d'"' -f2 | sed 's/&#038;/\&/g')
check 'attachment download with key' '[ -n "$FILE_URL" ] && [ "$(code "$FILE_URL")" = 200 ] && cmp -s "$WORK/body" "$FIX/pixel.png" && grep -qi "x-content-type-options: nosniff" "$WORK/head"'
check 'attachment without key is 404' '[ "$(code "${FILE_URL%%&sc_key=*}")" = 404 ]'
check 'wrong magic link shows no ticket' '[ "$(code "${LOCATION%%sc_key=*}sc_key=wrong")" = 200 ] && ! grep -q "Smoke Ticket" "$WORK/body"'

form
code -b "$WORK/jar" --data "sc_action=create&_sc_nonce=$NONCE&sc_ts=$(( $(date +%s) - 10 ))&sc_website=spam&sc_email=bot@example.com&sc_subject=Spam&sc_message=x" "$BASE/support/?sc_view=new" >/dev/null
form
STATUS=$(code -b "$WORK/jar" -F sc_action=create -F "_sc_nonce=$NONCE" -F "sc_ts=$(( $(date +%s) - 10 ))" -F sc_website= \
	-F sc_email=smoke@example.com -F "sc_subject=Bad file" -F sc_message=x -F "sc_files[]=@$FIX/script.php.txt;filename=evil.php" "$BASE/support/?sc_view=new")
check 'script upload rejected with a message' '[ "$STATUS" = 200 ] && grep -q "sc-notice--error" "$WORK/body"'
COUNT_AFTER=$(php "$DIR/smoke-setup.php")
check 'honeypot and rejected upload stored nothing' '[ $(( COUNT_AFTER - COUNT_BEFORE )) = 1 ]'
check 'no PHP errors in the server log' '! grep -qiE "php (fatal|warning|notice|deprecated).*support-captain" "$WORK/server.log"'

[ $FAILED = 0 ] && echo "All HTTP checks passed." || { echo "HTTP checks failed."; tail -20 "$WORK/server.log"; }
exit $FAILED
