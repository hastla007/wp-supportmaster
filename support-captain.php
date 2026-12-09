<?php
/**
 * Plugin Name:       Support Captain
 * Plugin URI:        https://github.com/hastla007/wp-supportmaster
 * Description:       Knowledge base and ticket system inside WordPress: articles with categories, live search, a customer ticket portal and the connection to Form Captain and the Captain Suite.
 * Version:           0.1.0-dev
 * Requires at least: 7.0
 * Requires PHP:      8.5
 * Author:            Captain Suite
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       support-captain
 * Domain Path:       /languages
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SUPPORT_CAPTAIN_VERSION', '0.1.0-dev' );
define( 'SUPPORT_CAPTAIN_FILE', __FILE__ );
define( 'SUPPORT_CAPTAIN_DIR', __DIR__ . '/' );
define( 'SUPPORT_CAPTAIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SUPPORT_CAPTAIN_MIN_WP', '7.0' );
define( 'SUPPORT_CAPTAIN_MIN_PHP', '8.5' );
define( 'SUPPORT_CAPTAIN_CONTRACT_VERSION', '1.0.0' );

if ( version_compare( PHP_VERSION, SUPPORT_CAPTAIN_MIN_PHP, '<' ) || version_compare( get_bloginfo( 'version' ), SUPPORT_CAPTAIN_MIN_WP, '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: 1: WordPress version, 2: PHP version */
					__( 'Support Captain requires WordPress %1$s and PHP %2$s or newer. The plugin is inactive.', 'support-captain' ),
					SUPPORT_CAPTAIN_MIN_WP,
					SUPPORT_CAPTAIN_MIN_PHP
				)
			) . '</p></div>';
		}
	);
	return;
}

if ( is_readable( __DIR__ . '/vendor/autoload.php' ) && ! class_exists( \SupportCaptain\Plugin::class, false ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}
require_once __DIR__ . '/src/Autoloader.php';
\SupportCaptain\Autoloader::register();
require_once __DIR__ . '/includes/functions.php';

register_activation_hook( __FILE__, array( \SupportCaptain\Install\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \SupportCaptain\Install\Deactivator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \SupportCaptain\Plugin::class, 'boot' ), 5 );
