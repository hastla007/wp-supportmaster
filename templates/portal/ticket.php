<?php
/**
 * One ticket with its conversation and the reply form.
 *
 * Override: <theme>/support-captain/portal/ticket.php
 *
 * @package SupportCaptain
 * @var array<string,mixed> $args
 */

use SupportCaptain\Support\Clock;
use SupportCaptain\Support\Format;
use SupportCaptain\Support\Template;
use SupportCaptain\Tickets\TicketStatus;

defined( 'ABSPATH' ) || exit;

$sc_ticket   = (array) ( $args['ticket'] ?? array() );
$sc_messages = (array) ( $args['messages'] ?? array() );
$sc_key      = (string) ( $args['key'] ?? '' );
$sc_base     = (string) $args['base_url'];
$sc_action   = add_query_arg( array_filter( array( 'sc_ticket' => (int) $sc_ticket['id'], 'sc_key' => $sc_key ) ), $sc_base );
$sc_iso      = static fn( ?string $iso ): string => Clock::display( null === $iso ? null : str_replace( array( 'T', 'Z' ), array( ' ', '' ), $iso ) );
?>
<div class="sc-portal sc-portal--ticket">
	<?php Template::output( 'portal/notice.php', $args ); ?>
	<?php if ( ! empty( $args['user_id'] ) ) : ?>
		<p><a href="<?php echo esc_url( $sc_base ); ?>">&larr; <?php esc_html_e( 'Back to my tickets', 'support-captain' ); ?></a></p>
	<?php endif; ?>

	<header class="sc-ticket__header">
		<h2>
			<span class="sc-ticket-number"><?php echo esc_html( (string) $sc_ticket['number'] ); ?></span>
			<?php echo esc_html( (string) $sc_ticket['subject'] ); ?>
		</h2>
		<p class="sc-ticket__meta">
			<span class="sc-status sc-status--<?php echo esc_attr( (string) $sc_ticket['status_base'] ); ?>"><?php echo esc_html( TicketStatus::label( (string) $sc_ticket['status'] ) ); ?></span>
			<span><?php echo esc_html( TicketStatus::priority_label( (string) $sc_ticket['priority'] ) ); ?></span>
			<span>
				<?php
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'Opened on %s', 'support-captain' ), $sc_iso( $sc_ticket['created_gmt'] ) ) );
				?>
			</span>
		</p>
	</header>

	<ol class="sc-conversation">
		<?php foreach ( $sc_messages as $sc_message ) : ?>
			<li class="sc-message sc-message--<?php echo esc_attr( (string) $sc_message['author_type'] ); ?>">
				<div class="sc-message__head">
					<strong>
						<?php
						if ( 'agent' === $sc_message['author_type'] ) {
							echo esc_html( '' !== $sc_message['author_name'] ? $sc_message['author_name'] : __( 'Support team', 'support-captain' ) );
						} elseif ( 'system' === $sc_message['author_type'] ) {
							esc_html_e( 'System', 'support-captain' );
						} else {
							esc_html_e( 'You', 'support-captain' );
						}
						?>
					</strong>
					<time datetime="<?php echo esc_attr( (string) $sc_message['created_gmt'] ); ?>"><?php echo esc_html( $sc_iso( $sc_message['created_gmt'] ) ); ?></time>
				</div>
				<div class="sc-message__body"><?php echo Format::message( (string) $sc_message['body'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Format::message(). ?></div>
				<?php
				Template::output(
					'portal/parts/attachments.php',
					array(
						'files' => (array) ( $sc_message['attachments'] ?? array() ),
						'key'   => $sc_key,
					)
				);
				?>
			</li>
		<?php endforeach; ?>
	</ol>

	<?php if ( ! empty( $args['can_reply'] ) ) : ?>
		<form method="post" class="sc-form sc-reply" enctype="multipart/form-data" action="<?php echo esc_url( $sc_action ); ?>">
			<input type="hidden" name="sc_action" value="reply">
			<input type="hidden" name="_sc_nonce" value="<?php echo esc_attr( (string) $args['nonce'] ); ?>">
			<input type="hidden" name="sc_ticket" value="<?php echo esc_attr( (string) $sc_ticket['id'] ); ?>">
			<input type="hidden" name="sc_key" value="<?php echo esc_attr( $sc_key ); ?>">
			<p class="sc-field">
				<label for="sc-reply"><?php esc_html_e( 'Your answer', 'support-captain' ); ?></label>
				<textarea id="sc-reply" name="sc_message" rows="6" required><?php echo esc_textarea( (string) ( $args['old']['message'] ?? '' ) ); ?></textarea>
			</p>
			<?php Template::output( 'portal/parts/files.php', $args ); ?>
			<?php if ( TicketStatus::is_closed( (string) $sc_ticket['status'] ) ) : ?>
				<p class="sc-portal__hint"><?php esc_html_e( 'This ticket is closed. Your answer reopens it.', 'support-captain' ); ?></p>
			<?php endif; ?>
			<p class="sc-actions"><button type="submit" class="sc-button"><?php esc_html_e( 'Send answer', 'support-captain' ); ?></button></p>
		</form>
	<?php endif; ?>

	<?php if ( ! empty( $args['can_close'] ) ) : ?>
		<form method="post" class="sc-form sc-close" action="<?php echo esc_url( $sc_action ); ?>">
			<input type="hidden" name="sc_action" value="close">
			<input type="hidden" name="_sc_nonce" value="<?php echo esc_attr( (string) $args['nonce'] ); ?>">
			<input type="hidden" name="sc_ticket" value="<?php echo esc_attr( (string) $sc_ticket['id'] ); ?>">
			<input type="hidden" name="sc_key" value="<?php echo esc_attr( $sc_key ); ?>">
			<button type="submit" class="sc-button sc-button--secondary"><?php esc_html_e( 'My problem is solved – close ticket', 'support-captain' ); ?></button>
		</form>
	<?php endif; ?>
</div>
