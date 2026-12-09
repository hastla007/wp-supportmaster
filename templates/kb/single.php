<?php
/**
 * Single knowledge base article.
 *
 * Override: <theme>/support-captain/kb/single.php
 *
 * @package SupportCaptain
 */

use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\KnowledgeBase\Search;
use SupportCaptain\KnowledgeBase\Tree;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Template;

defined( 'ABSPATH' ) || exit;

Template::header();
?>
<main id="primary" class="sc-kb sc-kb--single">
	<div class="sc-kb__inner">
		<?php
		while ( have_posts() ) :
			the_post();
			$sc_post = get_post();
			if ( ! $sc_post instanceof WP_Post || ! Search::visible( $sc_post ) ) {
				echo '<p class="sc-kb-empty">' . esc_html__( 'This article is not available.', 'support-captain' ) . '</p>';
				continue;
			}
			Template::output( 'kb/parts/breadcrumbs.php', array( 'trail' => Tree::breadcrumbs( null, $sc_post ) ) );
			Template::output( 'kb/parts/search.php', array( 'live' => Settings::bool( 'kb_live_search' ) ) );
			?>
			<article id="post-<?php the_ID(); ?>" <?php post_class( 'sc-kb-article' ); ?>>
				<header class="sc-kb-article__header">
					<h1 class="sc-kb-article__title"><?php the_title(); ?></h1>
					<p class="sc-kb-article__meta">
						<?php
						/* translators: %s: date */
						echo esc_html( sprintf( __( 'Updated on %s', 'support-captain' ), get_the_modified_date() ) );
						?>
					</p>
				</header>
				<?php
				/**
				 * Before the article text (Pro: table of contents).
				 *
				 * @param WP_Post $post
				 */
				do_action( 'support_captain_kb_before_article_v1', $sc_post );
				?>
				<div class="sc-kb-article__content entry-content">
					<?php the_content(); ?>
				</div>
				<?php
				/**
				 * After the article text (Pro: "Was this helpful?").
				 *
				 * @param WP_Post $post
				 */
				do_action( 'support_captain_kb_after_article_v1', $sc_post );

				$sc_terms   = get_the_terms( $sc_post, PostTypes::TAXONOMY );
				$sc_related = is_array( $sc_terms ) && isset( $sc_terms[0] )
					? array_filter( Tree::articles( (int) $sc_terms[0]->term_id, 6 ), static fn( WP_Post $p ): bool => $p->ID !== $sc_post->ID )
					: array();
				?>
				<?php if ( array() !== $sc_related ) : ?>
					<aside class="sc-kb-related">
						<h2><?php esc_html_e( 'Related articles', 'support-captain' ); ?></h2>
						<ul class="sc-kb-articles">
							<?php foreach ( array_slice( $sc_related, 0, 5 ) as $sc_rel ) : ?>
								<li><a href="<?php echo esc_url( (string) get_permalink( $sc_rel ) ); ?>"><?php echo esc_html( wp_strip_all_tags( get_the_title( $sc_rel ) ) ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					</aside>
				<?php endif; ?>
			</article>
		<?php endwhile; ?>

		<?php Template::output( 'kb/parts/contact.php' ); ?>
	</div>
</main>
<?php
Template::footer();
