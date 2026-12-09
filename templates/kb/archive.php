<?php
/**
 * Knowledge base home and search results.
 *
 * Override: <theme>/support-captain/kb/archive.php
 *
 * @package SupportCaptain
 */

use SupportCaptain\KnowledgeBase\Tree;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Template;

defined( 'ABSPATH' ) || exit;

Template::header();
$sc_is_search = is_search();
?>
<main id="primary" class="sc-kb sc-kb--archive">
	<div class="sc-kb__inner">
		<header class="sc-kb__header">
			<h1 class="sc-kb__title">
				<?php
				if ( $sc_is_search ) {
					/* translators: %s: search term */
					echo esc_html( sprintf( __( 'Search results for "%s"', 'support-captain' ), get_search_query( false ) ) );
				} else {
					esc_html_e( 'How can we help?', 'support-captain' );
				}
				?>
			</h1>
			<?php
			Template::output(
				'kb/parts/search.php',
				array(
					'value' => $sc_is_search ? get_search_query( false ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.UnsafeSearchQuery -- raw value, escaped with esc_attr() in the template.
					'live'  => Settings::bool( 'kb_live_search' ),
				)
			);
			?>
		</header>

		<?php if ( $sc_is_search ) : ?>
			<?php
			Template::output( 'kb/parts/breadcrumbs.php', array( 'trail' => array_merge( Tree::breadcrumbs(), array( array( __( 'Search', 'support-captain' ), '' ) ) ) ) );
			?>
			<?php if ( have_posts() ) : ?>
				<ul class="sc-kb-results">
					<?php
					while ( have_posts() ) :
						the_post();
						?>
						<li class="sc-kb-result">
							<a class="sc-kb-result__title" href="<?php the_permalink(); ?>"><?php the_title(); ?></a>
							<p class="sc-kb-result__excerpt"><?php echo esc_html( wp_trim_words( get_the_excerpt(), 30 ) ); ?></p>
						</li>
					<?php endwhile; ?>
				</ul>
				<?php the_posts_pagination(); ?>
			<?php else : ?>
				<?php do_action( 'support_captain_kb_search_missed_v1', get_search_query( false ), 'search' ); ?>
				<p class="sc-kb-empty"><?php esc_html_e( 'No articles found. Try other words or contact us.', 'support-captain' ); ?></p>
			<?php endif; ?>
		<?php else : ?>
			<?php
			Template::output(
				'kb/parts/categories.php',
				array(
					'parent'      => 0,
					'articles'    => 5,
					'show_counts' => Settings::bool( 'kb_show_counts' ),
				)
			);
			?>
		<?php endif; ?>

		<?php Template::output( 'kb/parts/contact.php' ); ?>
	</div>
</main>
<?php
Template::footer();
