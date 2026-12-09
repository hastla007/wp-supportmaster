<?php
/**
 * Deactivation: removes scheduled events and the knowledge base rewrite rules. Keeps all data.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Install;

final class Deactivator {

	public static function deactivate(): void {
		foreach ( Uninstaller::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		flush_rewrite_rules( false );
	}
}
