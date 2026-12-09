<?php
/**
 * Admin screen "Import": tickets from other help desks (Awesome Support, Fluent Support,
 * SupportCandy, KB Support) and articles from other documentation plugins. Runs in batches (one request per batch, the page continues by itself), so large help
 * desks do not hit time limits. Re-running is safe: already imported items are skipped.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Import\AwesomeSupportSource;
use SupportCaptain\Import\FluentSupportSource;
use SupportCaptain\Import\KbSupportSource;
use SupportCaptain\Import\KnowledgeBaseSource;
use SupportCaptain\Import\SupportCandySource;
use SupportCaptain\Import\TicketSource;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\Plugin;

final class ImportPage {

	public const SLUG   = 'support-captain-import';
	public const ACTION = 'support_captain_import';
	public const BATCH  = 20;

	private const STATE_PREFIX = 'support_captain_import_';

	/** @var array<string,TicketSource> */
	private array $sources = array();

	public function __construct(
		AwesomeSupportSource $awesome,
		FluentSupportSource $fluent,
		SupportCandySource $candy,
		KbSupportSource $kbs,
		private KnowledgeBaseSource $kb
	) {
		foreach ( array( $awesome, $fluent, $candy, $kbs ) as $source ) {
			$this->sources[ $source->id() ] = $source;
		}
	}

	public function register( Plugin $plugin ): void {
		add_action( 'support_captain_admin_menu_built_v1', array( $this, 'menu' ), 5 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function menu( string $parent ): void {
		add_submenu_page(
			$parent,
			__( 'Import ‹ Support Captain', 'support-captain' ),
			__( 'Import', 'support-captain' ),
			Capabilities::MANAGE_SETTINGS,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/** @return array<string,mixed> */
	private function state(): array {
		$state = get_transient( self::STATE_PREFIX . get_current_user_id() );
		return is_array( $state ) ? $state : array();
	}

	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to import data.', 'support-captain' ), 403 );
		}
		$state = $this->state();
		echo '<div class="wrap sc-admin"><h1>' . esc_html__( 'Import', 'support-captain' ) . '</h1>';

		if ( array() !== $state ) {
			$this->render_progress( $state );
		}

		echo '<p>' . esc_html__( 'The import copies data; the other plugin and its data stay unchanged. Already imported items are skipped, so you can run an import again at any time. Imported tickets send no e-mails.', 'support-captain' ) . '</p>';

		// Tickets.
		echo '<div class="sc-panel"><h2>' . esc_html__( 'Tickets', 'support-captain' ) . '</h2>';
		$found = false;
		foreach ( $this->sources as $source ) {
			$count = $source->count();
			if ( $count <= 0 ) {
				continue;
			}
			$found = true;
			/* translators: 1: plugin name, 2: number of tickets */
			echo '<p>' . esc_html( sprintf( _n( '%1$s: %2$d ticket found.', '%1$s: %2$d tickets found.', $count, 'support-captain' ), $source->label(), $count ) ) . '</p>';
			/* translators: %s: plugin name */
			$this->start_form( $source->id(), array(), sprintf( __( 'Import tickets from %s', 'support-captain' ), $source->label() ) );
		}
		if ( $found ) {
			echo '<p class="description">' . esc_html__( 'Replies, internal notes, attachments, status, priority and agent are taken over. Files that the attachment settings do not allow are skipped.', 'support-captain' ) . '</p>';
		} else {
			$labels = implode( ', ', array_map( static fn( TicketSource $s ): string => $s->label(), $this->sources ) );
			/* translators: %s: list of help desk plugins */
			echo '<p class="sc-muted">' . esc_html( sprintf( __( 'No tickets of a supported help desk found (supported: %s).', 'support-captain' ), $labels ) ) . '</p>';
		}
		echo '</div>';

		// Knowledge base.
		echo '<div class="sc-panel"><h2>' . esc_html__( 'Knowledge base articles', 'support-captain' ) . '</h2>';
		$candidates = $this->kb->candidates();
		if ( array() === $candidates ) {
			echo '<p class="sc-muted">' . esc_html__( 'No other post types with content found. Activate the documentation plugin you are coming from (e.g. BetterDocs, weDocs, Heroic KB) so its articles can be read.', 'support-captain' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Choose the post type of your current documentation. Shortcodes or blocks of the other plugin in the article text are copied as they are; check a few articles after the import.', 'support-captain' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="source" value="' . esc_attr( KnowledgeBaseSource::ID ) . '">';
			wp_nonce_field( self::ACTION );
			echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="sc-import-type">' . esc_html__( 'Articles from', 'support-captain' ) . '</label></th><td><select id="sc-import-type" name="post_type">';
			foreach ( $candidates as $type => $info ) {
				/* translators: 1: post type label, 2: technical name, 3: number of posts */
				printf( '<option value="%1$s">%2$s</option>', esc_attr( $type ), esc_html( sprintf( __( '%1$s (%2$s, %3$d)', 'support-captain' ), $info['label'], $type, $info['count'] ) ) );
			}
			echo '</select></td></tr><tr><th scope="row"><label for="sc-import-tax">' . esc_html__( 'Categories from', 'support-captain' ) . '</label></th><td><select id="sc-import-tax" name="taxonomy"><option value="">' . esc_html__( '— no categories —', 'support-captain' ) . '</option>';
			$first = reset( $candidates );
			foreach ( $candidates as $type => $info ) {
				foreach ( $info['taxonomies'] as $tax => $label ) {
					printf( '<option value="%1$s" data-type="%2$s" %3$s>%4$s</option>', esc_attr( $tax ), esc_attr( $type ), selected( $info === $first && $tax === $info['suggested_taxonomy'], true, false ), esc_html( $label . ' (' . $tax . ')' ) );
				}
			}
			echo '</select><p class="description">' . esc_html__( 'Only taxonomies of the chosen post type are used; the category tree is rebuilt.', 'support-captain' ) . '</p></td></tr></table>';
			submit_button( __( 'Import articles', 'support-captain' ), 'secondary' );
			echo '</form>';
			// Only offer the taxonomies of the chosen post type.
			echo "<script>(function(){var t=document.getElementById('sc-import-type'),x=document.getElementById('sc-import-tax');function f(){Array.prototype.forEach.call(x.options,function(o){if(o.value){o.hidden=o.getAttribute('data-type')!==t.value;if(o.hidden&&o.selected){x.value='';}}});}t.addEventListener('change',f);f();})();</script>";
		}
		echo '</div></div>';
	}

	/** @param array<string,string> $fields */
	private function start_form( string $source, array $fields, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="source" value="' . esc_attr( $source ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( self::ACTION );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	/** @param array<string,mixed> $state */
	private function render_progress( array $state ): void {
		$done = ! empty( $state['done'] );
		echo '<div class="notice ' . ( $done ? 'notice-success' : 'notice-info' ) . '"><p><strong>';
		echo esc_html( $done ? __( 'Import finished.', 'support-captain' ) : __( 'Import running – please keep this page open.', 'support-captain' ) );
		echo '</strong> ';
		printf(
			/* translators: 1: imported, 2: skipped, 3: failed, 4: total */
			esc_html__( 'Imported: %1$d, already there: %2$d, failed: %3$d (of %4$d).', 'support-captain' ),
			(int) $state['imported'],
			(int) $state['skipped'],
			(int) $state['failed'],
			(int) $state['total']
		);
		$remote = (int) ( $state['files_remote_skipped'] ?? 0 );
		$local  = (int) $state['files_skipped'] - $remote;
		if ( $local > 0 ) {
			/* translators: %d: number of files */
			echo ' ' . esc_html( sprintf( _n( '%d attachment was skipped (type or size not allowed).', '%d attachments were skipped (type or size not allowed).', $local, 'support-captain' ), $local ) );
		}
		if ( (int) ( $state['files_downloaded'] ?? 0 ) > 0 ) {
			/* translators: %d: number of files */
			echo ' ' . esc_html( sprintf( _n( '%d attachment was downloaded from a cloud storage.', '%d attachments were downloaded from a cloud storage.', (int) $state['files_downloaded'], 'support-captain' ), (int) $state['files_downloaded'] ) );
		}
		if ( $remote > 0 ) {
			/* translators: %d: number of files */
			echo ' ' . esc_html( sprintf( _n( '%d attachment in a cloud storage could not be downloaded (no public link) and was skipped.', '%d attachments in a cloud storage could not be downloaded (no public link) and were skipped.', $remote, 'support-captain' ), $remote ) );
		}
		echo '</p>';
		if ( ! $done ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="sc-import-continue">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="continue" value="1">';
			wp_nonce_field( self::ACTION );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Continue', 'support-captain' ) . '</button></p></form>';
			echo '<script>document.getElementById("sc-import-continue").submit();</script>';
		} else {
			delete_transient( self::STATE_PREFIX . get_current_user_id() );
		}
		echo '</div>';
	}

	public function handle(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to import data.', 'support-captain' ), 403 );
		}
		check_admin_referer( self::ACTION );
		wp_raise_memory_limit( 'admin' );

		$key   = self::STATE_PREFIX . get_current_user_id();
		$state = $this->state();
		if ( empty( $_POST['continue'] ) || array() === $state ) {
			$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
			$type   = isset( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';
			$tax    = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
			$state  = array(
				'source'               => $source,
				'post_type'            => $type,
				'taxonomy'             => $tax,
				'last_id'              => 0,
				'total'                => isset( $this->sources[ $source ] ) ? $this->sources[ $source ]->count() : $this->kb->count( $type ),
				'imported'             => 0,
				'skipped'              => 0,
				'failed'               => 0,
				'files_skipped'        => 0,
				'files_downloaded'     => 0,
				'files_remote_skipped' => 0,
				'done'                 => false,
			);
		}

		if ( isset( $this->sources[ $state['source'] ] ) ) {
			$batch = $this->sources[ $state['source'] ]->run_batch( (int) $state['last_id'], self::BATCH );
		} elseif ( KnowledgeBaseSource::ID === $state['source'] ) {
			$batch = $this->kb->run_batch( (string) $state['post_type'], (string) $state['taxonomy'], (int) $state['last_id'], self::BATCH );
		} else {
			wp_die( esc_html__( 'Unknown import source.', 'support-captain' ), 400 );
		}
		foreach ( array( 'imported', 'skipped', 'failed', 'files_skipped', 'files_downloaded', 'files_remote_skipped' ) as $counter ) {
			$state[ $counter ] = (int) ( $state[ $counter ] ?? 0 ) + (int) ( $batch[ $counter ] ?? 0 );
		}
		$state['last_id'] = $batch['last_id'];
		$state['done']    = $batch['done'];
		set_transient( $key, $state, HOUR_IN_SECONDS );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}
