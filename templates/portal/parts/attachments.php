<?php
/**
 * Attachment list of one message.
 *
 * Override: <theme>/support-captain/portal/parts/attachments.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args files: attachment DTOs, key: magic link key ('' when logged in)
 */

defined( 'ABSPATH' ) || exit;

$sc_files = (array) ( $args['files'] ?? array() );
if ( array() === $sc_files ) {
	return;
}
$sc_key = (string) ( $args['key'] ?? '' );
?>
<ul class="sc-attachments">
	<?php foreach ( $sc_files as $sc_file ) : ?>
		<?php $sc_url = '' !== $sc_key ? add_query_arg( 'sc_key', $sc_key, (string) $sc_file['url'] ) : (string) $sc_file['url']; ?>
		<li class="sc-attachment">
			<a href="<?php echo esc_url( $sc_url ); ?>" rel="nofollow noopener" target="_blank"><?php echo esc_html( (string) $sc_file['name'] ); ?></a>
			<span class="sc-muted">(<?php echo esc_html( size_format( (int) $sc_file['size'] ) ); ?>)</span>
		</li>
	<?php endforeach; ?>
</ul>
