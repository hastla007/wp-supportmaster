<?php
/**
 * Frontend templates of the knowledge base (archive, category, single article).
 *
 * Themes override them in `<theme>/support-captain/kb/` (see Support\Template). A theme that
 * ships its own `archive-captain_kb.php`, `single-captain_kb.php` or
 * `taxonomy-captain_kb_category.php` keeps full control: then the plugin does not interfere.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\KnowledgeBase;

use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Template;

final class Templates {

	public function register( Plugin $plugin ): void {
		add_filter( 'template_include', array( $this, 'template' ), 20 );
		add_action( 'pre_get_posts', array( $this, 'query' ) );
	}

	public function template( string $template ): string {
		$map = array();
		if ( is_singular( PostTypes::POST_TYPE ) ) {
			$map = array( 'single-' . PostTypes::POST_TYPE . '.php', 'kb/single.php' );
		} elseif ( is_tax( PostTypes::TAXONOMY ) ) {
			$map = array( 'taxonomy-' . PostTypes::TAXONOMY . '.php', 'kb/category.php' );
		} elseif ( is_post_type_archive( PostTypes::POST_TYPE ) || self::is_kb_search() ) {
			$map = array( 'archive-' . PostTypes::POST_TYPE . '.php', 'kb/archive.php' );
		}
		if ( array() === $map ) {
			return $template;
		}
		// The theme has its own WordPress template for this view.
		if ( '' !== locate_template( array( $map[0] ) ) ) {
			return $template;
		}
		$file = Template::locate( $map[1] );
		return '' !== $file ? $file : $template;
	}

	/** Search inside the knowledge base (search form posts `post_type=captain_kb`). */
	public static function is_kb_search(): bool {
		return is_search() && PostTypes::POST_TYPE === get_query_var( 'post_type' );
	}

	/** Articles per page and sort order in category and search views. */
	public function query( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( $query->is_tax( PostTypes::TAXONOMY ) ) {
			$query->set( 'posts_per_page', Settings::int( 'kb_per_page' ) );
			$query->set(
				'orderby',
				array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				)
			);
		} elseif ( $query->is_search() && PostTypes::POST_TYPE === $query->get( 'post_type' ) ) {
			$query->set( 'posts_per_page', Settings::int( 'kb_per_page' ) );
		}
	}
}
