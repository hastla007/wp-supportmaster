<?php
/**
 * Schema.org JSON-LD for the knowledge base: `TechArticle` and `BreadcrumbList` on articles,
 * `CollectionPage` + `BreadcrumbList` on categories.
 *
 * SEO plugins (Yoast SEO, Rank Math, SEOPress, All in One SEO) build their own graph for every
 * post type, so the core stays silent when one of them is active; the filter
 * `support_captain_kb_schema_v1` can force or change the output. FAQPage is deliberately not used:
 * search engines show FAQ results only for few authoritative sites, and articles are not FAQs.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\KnowledgeBase;

use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;

final class StructuredData {

	public function register( Plugin $plugin ): void {
		add_action( 'wp_head', array( $this, 'output' ), 20 );
	}

	public function output(): void {
		if ( ! Settings::bool( 'kb_schema' ) ) {
			return;
		}
		$graph = array();
		if ( is_singular( PostTypes::POST_TYPE ) ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post && ! post_password_required( $post ) ) {
				$graph = $this->article( $post );
			}
		} elseif ( is_tax( PostTypes::TAXONOMY ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$graph = $this->category( $term );
			}
		}
		/**
		 * JSON-LD graph of a knowledge base page. Return an empty array to print nothing.
		 *
		 * @param array<int,array<string,mixed>> $graph Default empty when an SEO plugin is active.
		 * @param bool                           $seo_plugin Whether an SEO plugin was detected.
		 */
		$graph = (array) apply_filters( 'support_captain_kb_schema_v1', $this->seo_plugin_active() ? array() : $graph, $this->seo_plugin_active() );
		if ( array() === $graph ) {
			return;
		}
		$json = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => array_values( $graph ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);
		if ( false !== $json ) {
			echo "<script type=\"application/ld+json\" class=\"support-captain-schema\">{$json}</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with JSON_HEX_TAG cannot close the script element.
		}
	}

	/** @return array<int,array<string,mixed>> */
	public function article( \WP_Post $post ): array {
		$url       = (string) get_permalink( $post );
		$terms     = get_the_terms( $post, PostTypes::TAXONOMY );
		$term      = is_array( $terms ) && isset( $terms[0] ) ? $terms[0] : null;
		$publisher = $this->publisher();
		$article   = array(
			'@type'            => 'TechArticle',
			'@id'              => $url . '#article',
			'headline'         => mb_substr( wp_strip_all_tags( get_the_title( $post ) ), 0, 110 ),
			'description'      => wp_strip_all_tags( get_the_excerpt( $post ) ),
			'datePublished'    => get_post_time( 'c', true, $post ),
			'dateModified'     => get_post_modified_time( 'c', true, $post ),
			'mainEntityOfPage' => $url,
			'inLanguage'       => get_bloginfo( 'language' ),
			'publisher'        => $publisher,
			'author'           => $publisher,
		);
		if ( $term instanceof \WP_Term ) {
			$article['articleSection'] = $term->name;
		}
		$image = get_the_post_thumbnail_url( $post, 'full' );
		if ( $image ) {
			$article['image'] = $image;
		}
		return array( $article, $this->breadcrumbs( Tree::breadcrumbs( null, $post ), $url ) );
	}

	/** @return array<int,array<string,mixed>> */
	public function category( \WP_Term $term ): array {
		$link = get_term_link( $term );
		$url  = is_string( $link ) ? $link : '';
		return array(
			array(
				'@type'       => 'CollectionPage',
				'@id'         => $url . '#page',
				'url'         => $url,
				'name'        => $term->name,
				'description' => wp_strip_all_tags( term_description( $term ) ),
				'inLanguage'  => get_bloginfo( 'language' ),
			),
			$this->breadcrumbs( Tree::breadcrumbs( $term ), $url ),
		);
	}

	/**
	 * @param array<int,array{0:string,1:string}> $trail From Tree::breadcrumbs(); the last entry is the current page.
	 * @return array<string,mixed>
	 */
	private function breadcrumbs( array $trail, string $current_url ): array {
		$items = array();
		$last  = count( $trail ) - 1;
		foreach ( array_values( $trail ) as $i => $crumb ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => (string) $crumb[0],
				'item'     => '' !== (string) $crumb[1] ? (string) $crumb[1] : ( $i === $last ? $current_url : home_url( '/' ) ),
			);
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $current_url . '#breadcrumb',
			'itemListElement' => $items,
		);
	}

	/** @return array<string,mixed> */
	private function publisher(): array {
		$org  = array(
			'@type' => 'Organization',
			'name'  => wp_strip_all_tags( get_bloginfo( 'name' ) ),
			'url'   => home_url( '/' ),
		);
		$logo = get_site_icon_url( 512 );
		if ( $logo ) {
			$org['logo'] = $logo;
		}
		return $org;
	}

	private function seo_plugin_active(): bool {
		return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'AIOSEO_VERSION' );
	}
}
