<?php
/**
 * Shortcodes:
 *
 * - [support_captain_kb parent="0" articles="5"]  knowledge base home: search and category grid
 * - [support_captain_kb_search placeholder="…"]    search box with live results
 * - [support_captain_portal]                       customer ticket portal (see Portal)
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Frontend;

use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Template;

final class Shortcodes {

	public function __construct( private Portal $portal ) {}

	public function register( Plugin $plugin ): void {
		add_action(
			'init',
			function (): void {
				add_shortcode( 'support_captain_kb', array( $this, 'kb' ) );
				add_shortcode( 'support_captain_kb_search', array( $this, 'search' ) );
				add_shortcode( 'support_captain_portal', array( $this, 'portal' ) );
			}
		);
	}

	/** @param array<string,string>|string $atts */
	public function kb( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'parent'      => '0',
				'articles'    => '5',
				'search'      => 'yes',
				'show_counts' => Settings::bool( 'kb_show_counts' ) ? 'yes' : 'no',
			),
			is_array( $atts ) ? $atts : array(),
			'support_captain_kb'
		);
		Assets::enqueue();
		$out = '<div class="sc-kb sc-kb--embed">';
		if ( 'yes' === $atts['search'] ) {
			$out .= Template::render( 'kb/parts/search.php', array( 'live' => Settings::bool( 'kb_live_search' ) ) );
		}
		$out .= Template::render(
			'kb/parts/categories.php',
			array(
				'parent'      => absint( $atts['parent'] ),
				'articles'    => min( 20, absint( $atts['articles'] ) ),
				'show_counts' => 'yes' === $atts['show_counts'],
			)
		);
		return $out . '</div>';
	}

	/** @param array<string,string>|string $atts */
	public function search( $atts = array() ): string {
		$atts = shortcode_atts(
			array( 'placeholder' => __( 'Search the knowledge base …', 'support-captain' ) ),
			is_array( $atts ) ? $atts : array(),
			'support_captain_kb_search'
		);
		Assets::enqueue();
		return '<div class="sc-kb sc-kb--embed">' . Template::render(
			'kb/parts/search.php',
			array(
				'placeholder' => $atts['placeholder'],
				'live'        => Settings::bool( 'kb_live_search' ),
			)
		) . '</div>';
	}

	/** @param array<string,string>|string $atts */
	public function portal( $atts = array() ): string {
		Assets::enqueue();
		return $this->portal->render();
	}
}
