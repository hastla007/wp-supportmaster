<?php
/**
 * File upload field of the portal forms.
 *
 * Override: <theme>/support-captain/portal/parts/files.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args uploads: array{enabled:bool,accept:string,max_files:int,max_size:string}
 */

defined( 'ABSPATH' ) || exit;

$sc_up = (array) ( $args['uploads'] ?? array() );
if ( empty( $sc_up['enabled'] ) ) {
	return;
}
$sc_id = 'sc-files-' . wp_unique_id();
?>
<p class="sc-field sc-field--files">
	<label for="<?php echo esc_attr( $sc_id ); ?>"><?php esc_html_e( 'Attachments', 'support-captain' ); ?></label>
	<input type="file" id="<?php echo esc_attr( $sc_id ); ?>" name="sc_files[]" <?php echo (int) $sc_up['max_files'] > 1 ? 'multiple' : ''; ?> accept="<?php echo esc_attr( (string) $sc_up['accept'] ); ?>" aria-describedby="<?php echo esc_attr( $sc_id ); ?>-help">
	<small id="<?php echo esc_attr( $sc_id ); ?>-help" class="sc-help">
		<?php
		/* translators: 1: number of files, 2: size such as "5 MB" */
		echo esc_html( sprintf( _n( 'Up to %1$d file, max. %2$s each.', 'Up to %1$d files, max. %2$s each.', (int) $sc_up['max_files'], 'support-captain' ), (int) $sc_up['max_files'], (string) $sc_up['max_size'] ) );
		?>
	</small>
</p>
