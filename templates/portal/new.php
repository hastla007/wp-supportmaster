<?php
/**
 * New ticket form.
 *
 * Override: <theme>/support-captain/portal/new.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args
 */

use SupportCaptain\Support\Template;

defined( 'ABSPATH' ) || exit;

$sc_old     = (array) ( $args['old'] ?? array() );
$sc_user_id = (int) ( $args['user_id'] ?? 0 );
$sc_prio    = '' !== (string) ( $sc_old['priority'] ?? '' ) ? (string) $sc_old['priority'] : (string) $args['default_priority'];
?>
<div class="sc-portal sc-portal--new">
	<?php Template::output( 'portal/notice.php', $args ); ?>
	<h2><?php esc_html_e( 'Open a new ticket', 'support-captain' ); ?></h2>
	<?php if ( $sc_user_id ) : ?>
		<p><a href="<?php echo esc_url( (string) $args['base_url'] ); ?>">&larr; <?php esc_html_e( 'Back to my tickets', 'support-captain' ); ?></a></p>
	<?php endif; ?>

	<form method="post" class="sc-form" enctype="multipart/form-data" action="<?php echo esc_url( add_query_arg( 'sc_view', 'new', (string) $args['base_url'] ) ); ?>">
		<input type="hidden" name="sc_action" value="create">
		<input type="hidden" name="_sc_nonce" value="<?php echo esc_attr( (string) $args['nonce'] ); ?>">
		<input type="hidden" name="sc_ts" value="<?php echo esc_attr( (string) time() ); ?>">
		<p class="sc-hp" aria-hidden="true"><label>Website <input type="text" name="sc_website" tabindex="-1" autocomplete="off"></label></p>

		<?php if ( ! $sc_user_id ) : ?>
			<p class="sc-field">
				<label for="sc-name"><?php esc_html_e( 'Your name', 'support-captain' ); ?></label>
				<input type="text" id="sc-name" name="sc_name" value="<?php echo esc_attr( (string) ( $sc_old['name'] ?? '' ) ); ?>" autocomplete="name" maxlength="190">
			</p>
			<p class="sc-field">
				<label for="sc-email"><?php esc_html_e( 'E-mail address', 'support-captain' ); ?> <span class="sc-required" aria-hidden="true">*</span></label>
				<input type="email" id="sc-email" name="sc_email" value="<?php echo esc_attr( (string) ( $sc_old['email'] ?? '' ) ); ?>" autocomplete="email" required>
			</p>
		<?php endif; ?>

		<div class="sc-field">
			<label for="sc-subject"><?php esc_html_e( 'Subject', 'support-captain' ); ?> <span class="sc-required" aria-hidden="true">*</span></label>
			<input type="text" id="sc-subject" name="sc_subject" value="<?php echo esc_attr( (string) ( $sc_old['subject'] ?? '' ) ); ?>" maxlength="190" required
				<?php if ( ! empty( $args['live_search'] ) ) : ?>
					data-sc-kb-suggest aria-describedby="sc-subject-suggest"
				<?php endif; ?>
			>
			<?php if ( ! empty( $args['live_search'] ) ) : ?>
				<div id="sc-subject-suggest" class="sc-kb-suggest" aria-live="polite" data-title="<?php esc_attr_e( 'These articles might already answer your question:', 'support-captain' ); ?>" hidden></div>
			<?php endif; ?>
		</div>

		<p class="sc-field">
			<label for="sc-priority"><?php esc_html_e( 'Priority', 'support-captain' ); ?></label>
			<select id="sc-priority" name="sc_priority">
				<?php foreach ( (array) $args['priorities'] as $sc_key => $sc_label ) : ?>
					<option value="<?php echo esc_attr( (string) $sc_key ); ?>" <?php selected( $sc_prio, (string) $sc_key ); ?>><?php echo esc_html( (string) $sc_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>

		<p class="sc-field">
			<label for="sc-message"><?php esc_html_e( 'How can we help?', 'support-captain' ); ?> <span class="sc-required" aria-hidden="true">*</span></label>
			<textarea id="sc-message" name="sc_message" rows="8" required><?php echo esc_textarea( (string) ( $sc_old['message'] ?? '' ) ); ?></textarea>
		</p>

		<?php Template::output( 'portal/parts/files.php', $args ); ?>

		<?php
		/**
		 * Extra fields in the new ticket form (Pro: department, custom fields).
		 *
		 * @param array<string,mixed> $args
		 */
		do_action( 'support_captain_portal_new_fields_v1', $args );
		?>

		<p class="sc-actions"><button type="submit" class="sc-button"><?php esc_html_e( 'Send ticket', 'support-captain' ); ?></button></p>
	</form>

	<?php if ( ! $sc_user_id ) : ?>
		<p class="sc-portal__hint">
			<a href="<?php echo esc_url( add_query_arg( 'sc_view', 'lookup', (string) $args['base_url'] ) ); ?>"><?php esc_html_e( 'Already opened a ticket? Get your ticket links by e-mail.', 'support-captain' ); ?></a>
			&middot;
			<a href="<?php echo esc_url( wp_login_url( (string) $args['base_url'] ) ); ?>"><?php esc_html_e( 'Log in', 'support-captain' ); ?></a>
		</p>
	<?php endif; ?>
</div>
