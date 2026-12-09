<?php
/**
 * Activation: run migrations, register capabilities, defaults and rewrite rules. Never deletes data.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Install;

use SupportCaptain\Database\Migrator;
use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\Settings\Settings;

final class Activator {

	public const REDIRECT_OPTION = 'support_captain_activation_redirect';

	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			// Every site installs itself on its first request (maybe_upgrade()).
			return;
		}
		self::install_site();
		add_option( self::REDIRECT_OPTION, 1, '', false );
	}

	/** Runs on every load; installs or upgrades when the schema version differs. */
	public static function maybe_upgrade(): void {
		$migrator = new Migrator();
		if ( $migrator->needs_migration() ) {
			self::install_site();
		}
	}

	private static function install_site(): void {
		( new Migrator() )->migrate();
		Capabilities::install();
		Settings::ensure_defaults();
		// Rewrite rules for the knowledge base: flushed on the next request after init registered them.
		update_option( PostTypes::FLUSH_OPTION, 1, false );
	}
}
