<?php
/**
 * Knowledge base category with subcategories and articles.
 *
 * Override: <theme>/support-captain/kb/category.php
 *
 * @package SupportCaptain
 */

use SupportCaptain\KnowledgeBase\CategoryMeta;
use SupportCaptain\KnowledgeBase\Tree;
use SupportCaptain\Settings\Settings;
use SupportCaptain\Support\Template;

defined( 'ABSPATH' ) || exit;

Template::header();
$sc_term = get_queried_object();
$sc_term = $sc_term instanceof WP_Term ? $sc_term : null;
$sc_meta = $sc_term ? CategoryMeta::get( (int) $sc_term->term_id ) : array(
	'icon'  => '',
	'color' => '',
);
?>
<main id="primary" class="sc-kb sc-kb--category" style="<?php echo esc_attr( '' !== $sc_meta['color'] ? '--sc-accent:' . $sc_meta['color'] : '' ); ?>">
	<div class="sc-kb__inner">
		<?php Template::output( 'kb/parts/breadcrumbs.php', array( 'trail' => Tree::breadcrumbs( $sc_term ) ) ); ?>
		<header class="sc-kb__header">
			<h1 class="sc-kb__title">
				<?php echo CategoryMeta::icon_html( $sc_meta['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php single_term_title(); ?>
			</h1>
			<?php if ( $sc_term && '' !== $sc_term->description ) : ?>
				<p class="sc-kb__description"><?php echo esc_html( $sc_term->description ); ?></p>
			<?php endif; ?>
			<?php Template::output( 'kb/parts/search.php', array( 'live' => Settings::bool( 'kb_live_search' ) ) ); ?>
		</header>

		<?php
		if ( $sc_term ) {
			Template::output(
				'kb/parts/categories.php',
				array(
					'parent'      => (int) $sc_term->term_id,
					'articles'    => 3,
					'show_counts' => Settings::bool( 'kb_show_counts' ),
				)
			);
		}
		?>

		<?php if ( have_posts() ) : ?>
			<ul class="sc-kb-results">
				<?php
				while ( have_posts() ) :
					the_post();
					if ( ! \SupportCaptain\KnowledgeBase\Search::visible( get_post() ) ) {
						continue;
					}
					?>
					<li class="sc-kb-result">
						<a class="sc-kb-result__title" href="<?php the_permalink(); ?>"><?php the_title(); ?></a>
						<p class="sc-kb-result__excerpt"><?php echo esc_html( wp_trim_words( get_the_excerpt(), 30 ) ); ?></p>
					</li>
				<?php endwhile; ?>
			</ul>
			<?php the_posts_pagination(); ?>
		<?php elseif ( $sc_term && array() === Tree::children( (int) $sc_term->term_id ) ) : ?>
			<p class="sc-kb-empty"><?php esc_html_e( 'This category has no articles yet.', 'support-captain' ); ?></p>
		<?php endif; ?>

		<?php Template::output( 'kb/parts/contact.php' ); ?>
	</div>
</main>
<?php
Template::footer();
