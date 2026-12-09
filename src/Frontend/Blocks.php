<?php
/**
 * Dynamic blocks (server-rendered, no build step): knowledge base, KB search and ticket portal.
 * Metadata in blocks/<name>/block.json; the editor shows a server-side preview.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Frontend;

use SupportCaptain\Plugin;

final class Blocks {

	public const EDITOR_SCRIPT = 'support-captain-blocks';

	public function __construct( private Shortcodes $shortcodes ) {}

	public function register( Plugin $plugin ): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
	}

	public function register_blocks(): void {
		wp_register_script(
			self::EDITOR_SCRIPT,
			SUPPORT_CAPTAIN_URL . 'assets/js/blocks.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			SUPPORT_CAPTAIN_VERSION,
			true
		);
		wp_set_script_translations( self::EDITOR_SCRIPT, 'support-captain', SUPPORT_CAPTAIN_DIR . 'languages' );

		register_block_type(
			SUPPORT_CAPTAIN_DIR . 'blocks/kb',
			array(
				'render_callback' => fn( array $attrs ): string => $this->shortcodes->kb(
					array(
						'articles' => (string) ( $attrs['articles'] ?? 5 ),
						'search'   => ! empty( $attrs['showSearch'] ) ? 'yes' : 'no',
					)
				),
			)
		);
		register_block_type(
			SUPPORT_CAPTAIN_DIR . 'blocks/kb-search',
			array(
				'render_callback' => fn( array $attrs ): string => $this->shortcodes->search(
					isset( $attrs['placeholder'] ) && '' !== $attrs['placeholder'] ? array( 'placeholder' => (string) $attrs['placeholder'] ) : array()
				),
			)
		);
		register_block_type(
			SUPPORT_CAPTAIN_DIR . 'blocks/portal',
			array(
				'render_callback' => fn(): string => $this->shortcodes->portal(),
			)
		);
	}
}
