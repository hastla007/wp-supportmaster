<?php
/**
 * Versioned, repeatable schema migrations. Steps must be idempotent (dbDelta).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Database;

use SupportCaptain\Support\Clock;

final class Migrator {

	public const TARGET_VERSION = 2;
	public const OPTION_VERSION = 'support_captain_db_version';
	public const OPTION_STATE   = 'support_captain_migration_state';

	/** @return array<int,callable():void> */
	private function steps(): array {
		return array(
			1 => array( $this, 'install_v1' ),
			2 => array( $this, 'install_v1' ), // dbDelta adds the attachments table.
		);
	}

	public function installed_version(): int {
		return (int) get_option( self::OPTION_VERSION, 0 );
	}

	public function needs_migration(): bool {
		return $this->installed_version() < self::TARGET_VERSION;
	}

	/**
	 * Runs all pending migrations. On failure the stored version stays at the last successful
	 * step and the error is recorded for the dashboard.
	 */
	public function migrate(): bool {
		$current = $this->installed_version();
		if ( $current > self::TARGET_VERSION ) {
			update_option( self::OPTION_STATE, array( 'error' => 'schema_newer_than_plugin', 'installed' => $current ), false );
			return false;
		}
		foreach ( $this->steps() as $version => $step ) {
			if ( $version <= $current ) {
				continue;
			}
			try {
				$step();
				$this->verify();
			} catch ( \Throwable $e ) {
				update_option(
					self::OPTION_STATE,
					array(
						'target'      => $version,
						'started_gmt' => Clock::now(),
						'error'       => 'migration_failed',
						'detail'      => substr( $e->getMessage(), 0, 200 ),
					),
					false
				);
				return false;
			}
			update_option( self::OPTION_VERSION, $version, true );
			$current = $version;
		}
		delete_option( self::OPTION_STATE );
		return true;
	}

	public function install_v1(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( Schema::definitions() as $sql ) {
			dbDelta( $sql );
		}
	}

	/** Throws when a table is missing after a step. */
	private function verify(): void {
		global $wpdb;
		foreach ( Tables::ALL as $table ) {
			$name  = Tables::name( $table );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
			if ( $found !== $name ) {
				throw new \RuntimeException( 'Table missing: ' . $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
	}

	/** Error code of the last failed migration or ''. */
	public static function last_error(): string {
		$state = get_option( self::OPTION_STATE, null );
		return is_array( $state ) ? (string) ( $state['error'] ?? '' ) : '';
	}
}
