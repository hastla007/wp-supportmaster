<?php
/**
 * Knowledge base search (live search in the frontend, REST, ticket form suggestions).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\KnowledgeBase;

use SupportCaptain\Settings\Settings;

final class Search {

	public const MIN_LENGTH = 2;
	public const MAX_LENGTH = 100;

	/**
	 * Searches published articles.
	 *
	 * @return array<int,array{id:int,title:string,url:string,excerpt:string,category:string}>
	 */
	public function search( string $term, int $limit = 0, string $origin = 'search' ): array {
		$term = trim( mb_substr( sanitize_text_field( $term ), 0, self::MAX_LENGTH ) );
		if ( mb_strlen( $term ) < self::MIN_LENGTH ) {
			return array();
		}
		$limit = $limit > 0 ? min( 20, $limit ) : Settings::int( 'kb_search_limit' );

		$args = array(
			'post_type'           => PostTypes::POST_TYPE,
			'post_status'         => 'publish',
			's'                   => $term,
			'posts_per_page'      => $limit,
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'orderby'             => 'relevance',
		);
		/**
		 * Query arguments of the knowledge base search (Pro: hide private articles, boost by rating).
		 *
		 * @param array<string,mixed> $args   WP_Query arguments.
		 * @param string              $term   Search term.
		 * @param string              $origin search | rest | deflection
		 */
		$args  = (array) apply_filters( 'support_captain_kb_search_args_v1', $args, $term, $origin );
		$query = new \WP_Query( $args );

		$results = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post || ! self::visible( $post ) ) {
				continue;
			}
			$terms     = get_the_terms( $post, PostTypes::TAXONOMY );
			$results[] = array(
				'id'       => (int) $post->ID,
				'title'    => wp_strip_all_tags( get_the_title( $post ) ),
				'url'      => (string) get_permalink( $post ),
				'excerpt'  => wp_trim_words( wp_strip_all_tags( has_excerpt( $post ) ? $post->post_excerpt : strip_shortcodes( $post->post_content ) ), 22 ),
				'category' => is_array( $terms ) && isset( $terms[0] ) ? $terms[0]->name : '',
			);
		}

		if ( array() === $results ) {
			/**
			 * A search found nothing (Pro: report of content gaps).
			 *
			 * @param string $term
			 * @param string $origin
			 */
			do_action( 'support_captain_kb_search_missed_v1', $term, $origin );
		}
		/**
		 * Results of a knowledge base search.
		 *
		 * @param array<int,array<string,mixed>> $results
		 * @param string                         $term
		 * @param string                         $origin
		 */
		return (array) apply_filters( 'support_captain_kb_search_results_v1', $results, $term, $origin );
	}

	/**
	 * Whether the current visitor may see an article. Default: published and not password protected.
	 * Support Captain Pro restricts private articles to logged-in users or roles here.
	 */
	public static function visible( \WP_Post $post ): bool {
		$visible = 'publish' === $post->post_status && '' === $post->post_password;
		/**
		 * @param bool     $visible
		 * @param \WP_Post $post
		 */
		return (bool) apply_filters( 'support_captain_kb_article_visible_v1', $visible, $post );
	}
}
