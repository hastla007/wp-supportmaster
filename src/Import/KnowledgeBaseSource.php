<?php
/**
 * Copies articles of another documentation plugin into the knowledge base: any post type with
 * an optional category taxonomy (BetterDocs, weDocs, Heroic KB, Echo Knowledge Base, …). The
 * source stays untouched; the copy keeps title, content, excerpt, author, publication date, order, featured
 * image and the category tree. Idempotent through the post meta `_support_captain_source`.
 *
 * The user picks the source post type and taxonomy on the import screen, so no internal names of
 * other plugins are assumed.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Import;

use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\Tickets\SavedReplies;

final class KnowledgeBaseSource {

	public const ID          = 'kb';
	public const META_SOURCE = '_support_captain_source';
	public const TERM_SOURCE = 'support_captain_source_term';

	/** Known documentation post types => their category taxonomy (preselection only). */
	private const KNOWN = array(
		'docs'               => 'doc_category',
		'ht_kb'              => 'ht_kb_category',
		'epkb_post_type_1'   => 'epkb_post_type_1_category',
		'kbs_article'        => 'article_category',
		'article'            => 'article_category',
		'knowledgebase'      => 'knowledgebase_category',
		'wpkb-knowledgebase' => 'wpkb-category',
	);

	/**
	 * Post types that can be imported: registered, not built in, not ours, with posts.
	 *
	 * @return array<string,array{label:string,count:int,taxonomies:array<string,string>,suggested_taxonomy:string}>
	 */
	public function candidates(): array {
		$out = array();
		foreach ( get_post_types( array( '_builtin' => false ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( PostTypes::POST_TYPE, SavedReplies::POST_TYPE, 'ticket', 'ticket_reply', 'ticket_history', 'ticket_log', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'product', 'shop_order', 'shop_coupon' ), true ) ) {
				continue;
			}
			$count = $this->count( $type->name );
			if ( 0 === $count ) {
				continue;
			}
			$taxonomies = array();
			foreach ( get_object_taxonomies( $type->name, 'objects' ) as $tax ) {
				$taxonomies[ $tax->name ] = (string) $tax->labels->name;
			}
			$suggested          = self::KNOWN[ $type->name ] ?? '';
			$out[ $type->name ] = array(
				'label'              => (string) $type->labels->name,
				'count'              => $count,
				'taxonomies'         => $taxonomies,
				'suggested_taxonomy' => isset( $taxonomies[ $suggested ] ) ? $suggested : (string) array_key_first( array_filter( $taxonomies, static fn( string $n, string $k ): bool => is_taxonomy_hierarchical( $k ), ARRAY_FILTER_USE_BOTH ) ),
			);
		}
		// Known documentation plugins first.
		uksort( $out, static fn( string $a, string $b ): int => (int) isset( self::KNOWN[ $b ] ) <=> (int) isset( self::KNOWN[ $a ] ) );
		return $out;
	}

	public function count( string $post_type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','private','draft','pending','future')", $post_type ) );
	}

	/**
	 * Copies the next articles after an ID.
	 *
	 * @return array{last_id:int,done:bool,imported:int,skipped:int,failed:int,files_skipped:int}
	 */
	public function run_batch( string $post_type, string $taxonomy, int $after_id, int $limit ): array {
		global $wpdb;
		$result = array(
			'last_id'       => $after_id,
			'done'          => true,
			'imported'      => 0,
			'skipped'       => 0,
			'failed'        => 0,
			'files_skipped' => 0,
		);
		if ( ! post_type_exists( $post_type ) || PostTypes::POST_TYPE === $post_type ) {
			return $result;
		}
		$taxonomy = '' !== $taxonomy && taxonomy_exists( $taxonomy ) && is_object_in_taxonomy( $post_type, $taxonomy ) ? $taxonomy : '';
		$ids      = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','private','draft','pending','future') AND ID > %d ORDER BY ID ASC LIMIT %d", $post_type, $after_id, $limit ) ) );

		$result['done'] = count( $ids ) < $limit;
		foreach ( $ids as $id ) {
			$result['last_id'] = $id;
			$ref               = $post_type . ':' . $id;
			if ( $this->find_copy( $ref ) ) {
				++$result['skipped'];
				continue;
			}
			$source = get_post( $id );
			if ( ! $source instanceof \WP_Post ) {
				++$result['failed'];
				continue;
			}
			$new_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'      => PostTypes::POST_TYPE,
						'post_title'     => $source->post_title,
						'post_content'   => $source->post_content,
						'post_excerpt'   => $source->post_excerpt,
						'post_status'    => 'future' === $source->post_status ? 'future' : $source->post_status,
						'post_author'    => (int) $source->post_author,
						'post_date'      => $source->post_date,
						'post_date_gmt'  => $source->post_date_gmt,
						'menu_order'     => (int) $source->menu_order,
						'post_name'      => $source->post_name,
						'comment_status' => 'closed',
						'meta_input'     => array( self::META_SOURCE => $ref ),
					)
				),
				true
			);
			if ( is_wp_error( $new_id ) || ! $new_id ) {
				++$result['failed'];
				continue;
			}
			$thumb = (int) get_post_thumbnail_id( $source );
			if ( $thumb ) {
				set_post_thumbnail( (int) $new_id, $thumb );
			}
			if ( '' !== $taxonomy ) {
				$terms = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'all' ) );
				if ( is_array( $terms ) && array() !== $terms ) {
					$mapped = array_filter( array_map( fn( \WP_Term $t ): int => $this->map_term( $t ), $terms ) );
					wp_set_object_terms( (int) $new_id, array_values( $mapped ), PostTypes::TAXONOMY );
				}
			}
			++$result['imported'];
		}
		return $result;
	}

	private function find_copy( string $ref ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND m.meta_key = %s AND m.meta_value = %s LIMIT 1", PostTypes::POST_TYPE, self::META_SOURCE, $ref ) );
	}

	/** Creates (once) the matching category, parents first. Returns the term ID or 0. */
	private function map_term( \WP_Term $term, int $depth = 0 ): int {
		$ref      = $term->taxonomy . ':' . $term->term_id;
		$existing = get_terms(
			array(
				'taxonomy'   => PostTypes::TAXONOMY,
				'hide_empty' => false,
				'number'     => 1,
				'fields'     => 'ids',
				'meta_key'   => self::TERM_SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time import.
				'meta_value' => $ref, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( is_array( $existing ) && isset( $existing[0] ) ) {
			return (int) $existing[0];
		}
		$parent = 0;
		if ( $term->parent && $depth < 10 ) {
			$parent_term = get_term( $term->parent, $term->taxonomy );
			if ( $parent_term instanceof \WP_Term ) {
				$parent = $this->map_term( $parent_term, $depth + 1 );
			}
		}
		$created = wp_insert_term(
			$term->name,
			PostTypes::TAXONOMY,
			array(
				'description' => $term->description,
				'parent'      => $parent,
				'slug'        => $term->slug,
			)
		);
		if ( is_wp_error( $created ) ) {
			// Same name already exists (e.g. created by hand): reuse it.
			$found = (int) $created->get_error_data( 'term_exists' );
			if ( ! $found ) {
				return 0;
			}
			$created = array( 'term_id' => $found );
		}
		update_term_meta( (int) $created['term_id'], self::TERM_SOURCE, $ref );
		return (int) $created['term_id'];
	}
}
