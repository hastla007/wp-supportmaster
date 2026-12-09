<?php
/**
 * Knowledge base: post type `captain_kb` and hierarchical taxonomy `captain_kb_category`.
 *
 * A normal post type brings permalinks, revisions, SEO plugins, the block editor and page
 * builders for free. Categories nest to any depth (categories and subcategories).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\KnowledgeBase;

use SupportCaptain\Admin\Menu;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;

final class PostTypes {

	public const POST_TYPE    = 'captain_kb';
	public const TAXONOMY     = 'captain_kb_category';
	public const FLUSH_OPTION = 'support_captain_flush_rewrite';

	public function register( Plugin $plugin ): void {
		add_action( 'init', array( $this, 'register_types' ), 5 );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'slug_changed' ), 10, 2 );
	}

	public function register_types(): void {
		$slug = self::slug();

		// Taxonomy first: its rules ("<slug>/category/<term>") must win over single articles.
		register_taxonomy(
			self::TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'              => __( 'KB categories', 'support-captain' ),
					'singular_name'     => __( 'KB category', 'support-captain' ),
					'search_items'      => __( 'Search categories', 'support-captain' ),
					'all_items'         => __( 'All categories', 'support-captain' ),
					'parent_item'       => __( 'Parent category', 'support-captain' ),
					'parent_item_colon' => __( 'Parent category:', 'support-captain' ),
					'edit_item'         => __( 'Edit category', 'support-captain' ),
					'update_item'       => __( 'Update category', 'support-captain' ),
					'add_new_item'      => __( 'Add new category', 'support-captain' ),
					'new_item_name'     => __( 'New category name', 'support-captain' ),
					'menu_name'         => __( 'Categories', 'support-captain' ),
					'back_to_items'     => __( '← Back to categories', 'support-captain' ),
				),
				'hierarchical'      => true,
				'public'            => true,
				'show_ui'           => true,
				'show_in_menu'      => true,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array(
					'slug'         => $slug . '/category',
					'with_front'   => false,
					'hierarchical' => true,
				),
			)
		);

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'                  => __( 'Knowledge base', 'support-captain' ),
					'singular_name'         => __( 'Article', 'support-captain' ),
					'menu_name'             => __( 'Knowledge base', 'support-captain' ),
					'all_items'             => __( 'Articles', 'support-captain' ),
					'add_new'               => __( 'Add article', 'support-captain' ),
					'add_new_item'          => __( 'Add new article', 'support-captain' ),
					'edit_item'             => __( 'Edit article', 'support-captain' ),
					'new_item'              => __( 'New article', 'support-captain' ),
					'view_item'             => __( 'View article', 'support-captain' ),
					'view_items'            => __( 'View knowledge base', 'support-captain' ),
					'search_items'          => __( 'Search articles', 'support-captain' ),
					'not_found'             => __( 'No articles found.', 'support-captain' ),
					'not_found_in_trash'    => __( 'No articles found in the trash.', 'support-captain' ),
					'archives'              => __( 'Knowledge base', 'support-captain' ),
					'item_published'        => __( 'Article published.', 'support-captain' ),
					'item_updated'          => __( 'Article updated.', 'support-captain' ),
					'filter_items_list'     => __( 'Filter articles', 'support-captain' ),
					'items_list'            => __( 'Articles list', 'support-captain' ),
					'items_list_navigation' => __( 'Articles list navigation', 'support-captain' ),
				),
				'public'          => true,
				'show_ui'         => true,
				'show_in_menu'    => Menu::SLUG,
				'show_in_rest'    => true,
				'has_archive'     => $slug,
				'hierarchical'    => false,
				'menu_icon'       => 'dashicons-book-alt',
				'capability_type' => 'post',
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor', 'excerpt', 'author', 'thumbnail', 'revisions', 'custom-fields', 'page-attributes' ),
				'taxonomies'      => array( self::TAXONOMY ),
				'rewrite'         => array(
					'slug'       => $slug,
					'with_front' => false,
				),
			)
		);
	}

	public static function slug(): string {
		$slug = Settings::string( 'kb_slug' );
		return '' !== $slug ? $slug : 'knowledgebase';
	}

	public function maybe_flush(): void {
		if ( get_option( self::FLUSH_OPTION ) ) {
			delete_option( self::FLUSH_OPTION );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * @param mixed $old
	 * @param mixed $new
	 */
	public function slug_changed( $old, $new ): void {
		$old_slug = is_array( $old ) ? (string) ( $old['kb_slug'] ?? '' ) : '';
		$new_slug = is_array( $new ) ? (string) ( $new['kb_slug'] ?? '' ) : '';
		if ( $old_slug !== $new_slug ) {
			update_option( self::FLUSH_OPTION, 1, false );
		}
	}
}
