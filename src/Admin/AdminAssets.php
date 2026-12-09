<?php
/**
 * Admin styles for Support Captain screens.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Plugin;

final class AdminAssets {

	public function register( Plugin $plugin ): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue( string $hook ): void {
		$screen = get_current_screen();
		$ours   = str_contains( $hook, 'support-captain' ) || ( $screen && \SupportCaptain\KnowledgeBase\PostTypes::TAXONOMY === $screen->taxonomy );
		if ( ! $ours ) {
			return;
		}
		wp_enqueue_style( 'support-captain-admin', SUPPORT_CAPTAIN_URL . 'assets/css/admin.css', array(), SUPPORT_CAPTAIN_VERSION );
	}
}
