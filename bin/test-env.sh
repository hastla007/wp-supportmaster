#!/usr/bin/env bash
# Sets up a throwaway WordPress with the SQLite drop-in and this plugin, for the integration and
# HTTP tests. Needs php (with pdo_sqlite), git and network access to github.com.
#
#   bin/test-env.sh /tmp/sc-wp            # WordPress 7.0.8 (WP_VERSION=… to change)
set -euo pipefail

DIR="${1:?usage: bin/test-env.sh <directory>}"
WP_VERSION="${WP_VERSION:-7.0.8}"
SQLITE_REF="${SQLITE_REF:-main}"
PLUGIN_SRC="$(cd "$(dirname "$0")/.." && pwd)"
SITE_URL="${SITE_URL:-http://localhost:8899}"

mkdir -p "$DIR"
cd "$DIR"
[ -d core ] || git clone -q --depth 1 --branch "$WP_VERSION" https://github.com/WordPress/WordPress.git core
[ -d sqlite ] || git clone -q --depth 1 --branch "$SQLITE_REF" https://github.com/WordPress/sqlite-database-integration.git sqlite

SQLITE_PLUGIN="$DIR/sqlite"
[ -f "$SQLITE_PLUGIN/db.copy" ] || SQLITE_PLUGIN="$DIR/sqlite/packages/plugin-sqlite-database-integration"
sed "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQLITE_PLUGIN#" "$SQLITE_PLUGIN/db.copy" > core/wp-content/db.php

cat > core/wp-config.php <<'PHP'
<?php
define( 'DB_NAME', 'wp' ); define( 'DB_USER', '' ); define( 'DB_PASSWORD', '' ); define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8mb4' ); define( 'DB_COLLATE', '' );
define( 'DB_DIR', __DIR__ . '/wp-content/database/' ); define( 'DB_FILE', '.ht.sqlite' );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $k ) { define( $k, 'test-' . $k ); }
$table_prefix = 'wp_';
define( 'WP_DEBUG', true ); define( 'WP_DEBUG_DISPLAY', true ); define( 'WP_DEBUG_LOG', false );
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once ABSPATH . 'wp-settings.php';
PHP

# Copy (not link) the plugin so plugin_dir_url() and realpath() behave like a normal install.
rm -rf core/wp-content/plugins/support-captain
mkdir -p core/wp-content/plugins/support-captain
(cd "$PLUGIN_SRC" && git ls-files -co --exclude-standard | grep -v '^vendor/' | tar cf - -T -) | tar xf - -C core/wp-content/plugins/support-captain

cat > install.php <<PHP
<?php
define( 'WP_INSTALLING', true );
\$_SERVER['HTTP_HOST'] = parse_url( '$SITE_URL', PHP_URL_HOST ) . ':' . parse_url( '$SITE_URL', PHP_URL_PORT );
\$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/core/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
if ( ! is_blog_installed() ) {
	wp_install( 'Support Captain Test', 'admin', 'admin@example.com', true, '', 'password' );
}
update_option( 'siteurl', '$SITE_URL' );
update_option( 'home', '$SITE_URL' );
update_option( 'permalink_structure', '/%postname%/' );
PHP
php install.php

cat > activate.php <<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/core/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$result = activate_plugin( 'support-captain/support-captain.php' );
if ( is_wp_error( $result ) ) { fwrite( STDERR, $result->get_error_message() . "\n" ); exit( 1 ); }
echo "Support Captain activated.\n";
PHP
php activate.php
