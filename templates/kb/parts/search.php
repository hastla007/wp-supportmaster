<?php
/**
 * Knowledge base search box with live results.
 *
 * Override: <theme>/support-captain/kb/parts/search.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args placeholder, value, live (bool)
 */

defined( 'ABSPATH' ) || exit;

$sc_placeholder = (string) ( $args['placeholder'] ?? __( 'Search the knowledge base …', 'support-captain' ) );
$sc_value       = (string) ( $args['value'] ?? '' );
$sc_live        = ! empty( $args['live'] );
$sc_id          = wp_unique_id( 'sc-kb-search-' );
?>
<form role="search" method="get" class="sc-kb-search" action="<?php echo esc_url( home_url( '/' ) ); ?>"<?php echo $sc_live ? ' data-sc-kb-search' : ''; ?>>
	<label class="screen-reader-text" for="<?php echo esc_attr( $sc_id ); ?>"><?php esc_html_e( 'Search the knowledge base', 'support-captain' ); ?></label>
	<input type="hidden" name="post_type" value="<?php echo esc_attr( \SupportCaptain\KnowledgeBase\PostTypes::POST_TYPE ); ?>">
	<input type="search" id="<?php echo esc_attr( $sc_id ); ?>" class="sc-kb-search__input" name="s" value="<?php echo esc_attr( $sc_value ); ?>" placeholder="<?php echo esc_attr( $sc_placeholder ); ?>" autocomplete="off"
		<?php if ( $sc_live ) : ?>
		role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="<?php echo esc_attr( $sc_id ); ?>-results"
		<?php endif; ?>
	>
	<button type="submit" class="sc-kb-search__button"><?php esc_html_e( 'Search', 'support-captain' ); ?></button>
	<?php if ( $sc_live ) : ?>
		<ul id="<?php echo esc_attr( $sc_id ); ?>-results" class="sc-kb-search__results" role="listbox" hidden></ul>
		<p class="sc-kb-search__status screen-reader-text" aria-live="polite"></p>
	<?php endif; ?>
</form>
