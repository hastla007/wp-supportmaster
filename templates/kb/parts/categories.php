<?php
/**
 * Category grid with subcategories and the first articles of each category.
 *
 * Override: <theme>/support-captain/kb/parts/categories.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args parent (int), articles (int), show_counts (bool)
 */

use SupportCaptain\KnowledgeBase\CategoryMeta;
use SupportCaptain\KnowledgeBase\Tree;

defined( 'ABSPATH' ) || exit;

$sc_parent     = (int) ( $args['parent'] ?? 0 );
$sc_articles   = (int) ( $args['articles'] ?? 5 );
$sc_show_count = ! empty( $args['show_counts'] );
$sc_categories = Tree::children( $sc_parent );

if ( array() === $sc_categories ) {
	if ( 0 === $sc_parent ) {
		echo '<p class="sc-kb-empty">' . esc_html__( 'No categories yet.', 'support-captain' ) . '</p>';
	}
	return;
}
?>
<div class="sc-kb-categories">
	<?php
	foreach ( $sc_categories as $sc_term ) :
		$sc_meta  = CategoryMeta::get( (int) $sc_term->term_id );
		$sc_link  = get_term_link( $sc_term );
		$sc_style = '' !== $sc_meta['color'] ? '--sc-accent:' . $sc_meta['color'] : '';
		$sc_subs  = Tree::children( (int) $sc_term->term_id );
		$sc_posts = $sc_articles > 0 ? Tree::articles( (int) $sc_term->term_id, $sc_articles ) : array();
		?>
		<section class="sc-kb-category" style="<?php echo esc_attr( $sc_style ); ?>">
			<h3 class="sc-kb-category__title">
				<?php echo CategoryMeta::icon_html( $sc_meta['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in icon_html(). ?>
				<a href="<?php echo esc_url( is_string( $sc_link ) ? $sc_link : '' ); ?>"><?php echo esc_html( $sc_term->name ); ?></a>
				<?php if ( $sc_show_count ) : ?>
					<span class="sc-kb-category__count"><?php echo esc_html( number_format_i18n( Tree::count_deep( $sc_term ) ) ); ?></span>
				<?php endif; ?>
			</h3>
			<?php if ( '' !== $sc_term->description ) : ?>
				<p class="sc-kb-category__description"><?php echo esc_html( $sc_term->description ); ?></p>
			<?php endif; ?>
			<?php if ( array() !== $sc_subs ) : ?>
				<ul class="sc-kb-subcategories">
					<?php
					foreach ( $sc_subs as $sc_sub ) :
						$sc_sub_link = get_term_link( $sc_sub );
						?>
						<li><a href="<?php echo esc_url( is_string( $sc_sub_link ) ? $sc_sub_link : '' ); ?>"><?php echo esc_html( $sc_sub->name ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( array() !== $sc_posts ) : ?>
				<ul class="sc-kb-articles">
					<?php foreach ( $sc_posts as $sc_post ) : ?>
						<li><a href="<?php echo esc_url( (string) get_permalink( $sc_post ) ); ?>"><?php echo esc_html( wp_strip_all_tags( get_the_title( $sc_post ) ) ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( is_string( $sc_link ) && $sc_term->count > count( $sc_posts ) ) : ?>
				<a class="sc-kb-category__more" href="<?php echo esc_url( $sc_link ); ?>">
					<?php
					/* translators: %s: category name */
					echo esc_html( sprintf( __( 'All articles in %s', 'support-captain' ), $sc_term->name ) );
					?>
				</a>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
</div>
