<?php
/**
 * Breadcrumbs of the knowledge base.
 *
 * Override: <theme>/support-captain/kb/parts/breadcrumbs.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args trail: list of [label, url]
 */

defined( 'ABSPATH' ) || exit;

$sc_trail = (array) ( $args['trail'] ?? array() );
if ( count( $sc_trail ) < 2 ) {
	return;
}
?>
<nav class="sc-kb-breadcrumbs" aria-label="<?php esc_attr_e( 'Breadcrumbs', 'support-captain' ); ?>">
	<ol>
		<?php foreach ( $sc_trail as $sc_i => $sc_crumb ) : ?>
			<li>
				<?php if ( '' !== $sc_crumb[1] && $sc_i < count( $sc_trail ) - 1 ) : ?>
					<a href="<?php echo esc_url( $sc_crumb[1] ); ?>"><?php echo esc_html( $sc_crumb[0] ); ?></a>
				<?php else : ?>
					<span aria-current="page"><?php echo esc_html( $sc_crumb[0] ); ?></span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
</nav>
