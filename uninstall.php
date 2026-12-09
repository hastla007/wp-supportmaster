<?php
/**
 * Uninstall: keeps all data unless the administrator enabled
 * "Delete all Support Captain data on uninstall" in the settings. See Install\Uninstaller.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Autoloader.php';
\SupportCaptain\Autoloader::register();

\SupportCaptain\Install\Uninstaller::run();
