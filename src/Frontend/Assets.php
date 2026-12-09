<?php
/**
 * Frontend assets. Plain CSS and JavaScript without a build step.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Frontend;

use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\KnowledgeBase\Templates;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;

final class Assets {

	public const STYLE  = 'support-captain';
	public const SEARCH = 'support-captain-kb-search';

	public function register( Plugin $plugin ): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_on_kb' ) );
	}

	public function register_assets(): void {
		wp_register_style( self::STYLE, SUPPORT_CAPTAIN_URL . 'assets/css/frontend.css', array( 'dashicons' ), SUPPORT_CAPTAIN_VERSION );
		wp_register_script(
			self::SEARCH,
			SUPPORT_CAPTAIN_URL . 'assets/js/kb-search.js',
			array(),
			SUPPORT_CAPTAIN_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			self::SEARCH,
			'supportCaptainSearch',
			array(
				'endpoint'  => esc_url_raw( rest_url( 'support-captain/v1/kb/search' ) ),
				'minLength' => \SupportCaptain\KnowledgeBase\Search::MIN_LENGTH,
				'i18n'      => array(
					/* translators: %d: number of results */
					'results'   => __( '%d articles found. Use the arrow keys to choose one.', 'support-captain' ),
					'noResults' => __( 'No matching articles.', 'support-captain' ),
					'viewAll'   => __( 'Show all results', 'support-captain' ),
				),
			)
		);
	}

	public function enqueue_on_kb(): void {
		if ( is_singular( PostTypes::POST_TYPE ) || is_tax( PostTypes::TAXONOMY ) || is_post_type_archive( PostTypes::POST_TYPE ) || Templates::is_kb_search() ) {
			self::enqueue();
		}
	}

	/** Called by templates, shortcodes and blocks. */
	public static function enqueue( bool $search = true ): void {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			( new self() )->register_assets();
		}
		wp_enqueue_style( self::STYLE );
		if ( $search && Settings::bool( 'kb_live_search' ) ) {
			wp_enqueue_script( self::SEARCH );
		}
	}
}
