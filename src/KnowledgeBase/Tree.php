<?php
/**
 * Category tree of the knowledge base (categories with subcategories and article lists).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\KnowledgeBase;

final class Tree {

	/**
	 * Child categories of a parent (0 = top level), ordered by name.
	 *
	 * @return \WP_Term[]
	 */
	public static function children( int $parent = 0 ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => PostTypes::TAXONOMY,
				'parent'     => $parent,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn( $t ): bool => $t instanceof \WP_Term ) ) : array();
	}

	/**
	 * Articles directly in a category (not in its subcategories).
	 *
	 * @return \WP_Post[]
	 */
	public static function articles( int $term_id, int $limit = 5 ): array {
		$posts = get_posts(
			array(
				'post_type'      => PostTypes::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy'         => PostTypes::TAXONOMY,
						'terms'            => $term_id,
						'include_children' => false,
					),
				),
			)
		);
		return array_values( array_filter( $posts, static fn( $p ): bool => $p instanceof \WP_Post && Search::visible( $p ) ) );
	}

	/** Number of published articles in a category including all subcategories. */
	public static function count_deep( \WP_Term $term ): int {
		$count = (int) $term->count;
		foreach ( get_term_children( (int) $term->term_id, PostTypes::TAXONOMY ) as $child_id ) {
			$child = get_term( (int) $child_id, PostTypes::TAXONOMY );
			if ( $child instanceof \WP_Term ) {
				$count += (int) $child->count;
			}
		}
		return $count;
	}

	/**
	 * Breadcrumb trail for a category or article: [ [label, url], … ].
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function breadcrumbs( ?\WP_Term $term = null, ?\WP_Post $post = null ): array {
		$trail = array( array( __( 'Knowledge base', 'support-captain' ), (string) get_post_type_archive_link( PostTypes::POST_TYPE ) ) );
		if ( null === $term && null !== $post ) {
			$terms = get_the_terms( $post, PostTypes::TAXONOMY );
			$term  = is_array( $terms ) && isset( $terms[0] ) ? $terms[0] : null;
		}
		if ( null !== $term ) {
			$ancestors = array_reverse( get_ancestors( (int) $term->term_id, PostTypes::TAXONOMY, 'taxonomy' ) );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor = get_term( (int) $ancestor_id, PostTypes::TAXONOMY );
				if ( $ancestor instanceof \WP_Term ) {
					$link    = get_term_link( $ancestor );
					$trail[] = array( $ancestor->name, is_string( $link ) ? $link : '' );
				}
			}
			$link    = get_term_link( $term );
			$trail[] = array( $term->name, is_string( $link ) ? $link : '' );
		}
		if ( null !== $post ) {
			$trail[] = array( wp_strip_all_tags( get_the_title( $post ) ), '' );
		}
		return $trail;
	}
}
