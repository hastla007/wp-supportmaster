<?php
/**
 * Uninstall: keeps tickets, articles and settings unless the administrator enabled
 * "Delete all Support Captain data on uninstall" (setting `remove_data_on_uninstall`).
 * In a network every site follows its own setting.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Install;

use SupportCaptain\Database\Tables;
use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\Settings\Settings;

final class Uninstaller {

	/** Every option Support Captain stores per site. */
	public const OPTIONS = array(
		Settings::OPTION,
		'support_captain_db_version',
		'support_captain_migration_state',
		'support_captain_activation_redirect',
		'support_captain_flush_rewrite',
		'support_captain_mail_status',
		'support_captain_mail_lock',
	);

	/** Cron hooks of a site (Pro adds its own). */
	public const CRON_HOOKS = array( 'support_captain_mail_fetch' );

	public static function run(): void {
		if ( is_multisite() ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::site();
				restore_current_blog();
			}
			return;
		}
		self::site();
	}

	private static function site(): void {
		$settings = get_option( Settings::OPTION, array() );
		if ( ! is_array( $settings ) || empty( $settings['remove_data_on_uninstall'] ) ) {
			return;
		}
		self::delete_attachment_files();
		global $wpdb;
		foreach ( Tables::ALL as $table ) {
			$name = Tables::name( $table );
			$wpdb->query( "DROP TABLE IF EXISTS `{$name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		// Knowledge base articles, saved replies and categories.
		$ids = get_posts(
			array(
				'post_type'        => array( PostTypes::POST_TYPE, \SupportCaptain\Tickets\SavedReplies::POST_TYPE ),
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		$terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", PostTypes::TAXONOMY ) );
		foreach ( $terms as $term_id ) {
			$wpdb->delete( $wpdb->termmeta, array( 'term_id' => (int) $term_id ) );
			$wpdb->delete( $wpdb->term_relationships, array( 'term_taxonomy_id' => (int) $term_id ) );
			$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => (int) $term_id, 'taxonomy' => PostTypes::TAXONOMY ) );
			$wpdb->delete( $wpdb->terms, array( 'term_id' => (int) $term_id ) );
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		Capabilities::uninstall();
	}

	/** Removes the private attachment folder (only files Support Captain created). */
	private static function delete_attachment_files(): void {
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( (string) $uploads['basedir'] ) . 'support-captain-private/';
		$base    = trailingslashit( (string) apply_filters( 'support_captain_attachment_dir_v1', $base ) );
		if ( ! is_dir( $base ) ) {
			return;
		}
		foreach ( (array) glob( $base . '*', GLOB_ONLYDIR ) as $dir ) {
			if ( ! preg_match( '#/\d+$#', (string) $dir ) ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( preg_match( '#/[a-f0-9]{32}$#', (string) $file ) ) {
					wp_delete_file( (string) $file );
				}
			}
			@rmdir( (string) $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		foreach ( array( '.htaccess', 'web.config', 'index.php' ) as $name ) {
			wp_delete_file( $base . $name );
		}
		@rmdir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
