<?php
/**
 * Icon and color of knowledge base categories (term meta), shown in the category tree.
 *
 * Icon: a Dashicons name (e.g. "dashicons-cart") or an emoji; color: hex value.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\KnowledgeBase;

use SupportCaptain\Plugin;

final class CategoryMeta {

	public const ICON  = 'support_captain_icon';
	public const COLOR = 'support_captain_color';

	public function register( Plugin $plugin ): void {
		add_action( 'init', array( $this, 'register_meta' ), 6 );
		add_action( PostTypes::TAXONOMY . '_add_form_fields', array( $this, 'add_fields' ) );
		add_action( PostTypes::TAXONOMY . '_edit_form_fields', array( $this, 'edit_fields' ) );
		add_action( 'created_' . PostTypes::TAXONOMY, array( $this, 'save' ) );
		add_action( 'edited_' . PostTypes::TAXONOMY, array( $this, 'save' ) );
		add_filter( 'manage_edit-' . PostTypes::TAXONOMY . '_columns', array( $this, 'columns' ) );
		add_filter( 'manage_' . PostTypes::TAXONOMY . '_custom_column', array( $this, 'column' ), 10, 3 );
	}

	public function register_meta(): void {
		register_term_meta(
			PostTypes::TAXONOMY,
			self::ICON,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => array( self::class, 'sanitize_icon' ),
			)
		);
		register_term_meta(
			PostTypes::TAXONOMY,
			self::COLOR,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => array( self::class, 'sanitize_color' ),
			)
		);
	}

	public static function sanitize_icon( mixed $value ): string {
		$value = trim( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ) );
		if ( preg_match( '/^dashicons-[a-z0-9-]+$/', $value ) ) {
			return $value;
		}
		// Short text such as an emoji.
		return mb_substr( $value, 0, 4 );
	}

	public static function sanitize_color( mixed $value ): string {
		$color = sanitize_hex_color( is_scalar( $value ) ? (string) $value : '' );
		return is_string( $color ) ? $color : '';
	}

	/** @return array{icon:string,color:string} */
	public static function get( int $term_id ): array {
		return array(
			'icon'  => (string) get_term_meta( $term_id, self::ICON, true ),
			'color' => (string) get_term_meta( $term_id, self::COLOR, true ),
		);
	}

	/** Icon as HTML (escaped). */
	public static function icon_html( string $icon ): string {
		if ( '' === $icon ) {
			$icon = 'dashicons-category';
		}
		if ( str_starts_with( $icon, 'dashicons-' ) ) {
			return '<span class="sc-kb-icon dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		}
		return '<span class="sc-kb-icon sc-kb-icon--text" aria-hidden="true">' . esc_html( $icon ) . '</span>';
	}

	public function add_fields(): void {
		wp_nonce_field( 'support_captain_term_meta', 'support_captain_term_nonce' );
		?>
		<div class="form-field">
			<label for="sc-term-icon"><?php esc_html_e( 'Icon', 'support-captain' ); ?></label>
			<input type="text" id="sc-term-icon" name="support_captain_icon" value="" placeholder="dashicons-cart">
			<p><?php esc_html_e( 'A Dashicons name (e.g. dashicons-cart) or an emoji.', 'support-captain' ); ?></p>
		</div>
		<div class="form-field">
			<label for="sc-term-color"><?php esc_html_e( 'Color', 'support-captain' ); ?></label>
			<input type="color" id="sc-term-color" name="support_captain_color" value="#1e6fd9">
		</div>
		<?php
	}

	public function edit_fields( \WP_Term $term ): void {
		$meta = self::get( (int) $term->term_id );
		wp_nonce_field( 'support_captain_term_meta', 'support_captain_term_nonce' );
		?>
		<tr class="form-field">
			<th scope="row"><label for="sc-term-icon"><?php esc_html_e( 'Icon', 'support-captain' ); ?></label></th>
			<td>
				<input type="text" id="sc-term-icon" name="support_captain_icon" value="<?php echo esc_attr( $meta['icon'] ); ?>" placeholder="dashicons-cart">
				<p class="description"><?php esc_html_e( 'A Dashicons name (e.g. dashicons-cart) or an emoji.', 'support-captain' ); ?></p>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="sc-term-color"><?php esc_html_e( 'Color', 'support-captain' ); ?></label></th>
			<td><input type="color" id="sc-term-color" name="support_captain_color" value="<?php echo esc_attr( '' !== $meta['color'] ? $meta['color'] : '#1e6fd9' ); ?>"></td>
		</tr>
		<?php
	}

	public function save( int $term_id ): void {
		if ( ! isset( $_POST['support_captain_term_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['support_captain_term_nonce'] ) ), 'support_captain_term_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		if ( isset( $_POST['support_captain_icon'] ) ) {
			update_term_meta( $term_id, self::ICON, self::sanitize_icon( wp_unslash( $_POST['support_captain_icon'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		if ( isset( $_POST['support_captain_color'] ) ) {
			update_term_meta( $term_id, self::COLOR, self::sanitize_color( wp_unslash( $_POST['support_captain_color'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
	}

	/**
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			if ( 'name' === $key ) {
				$out['sc_icon'] = '';
			}
			$out[ $key ] = $label;
		}
		return $out;
	}

	public function column( string $content, string $column, int $term_id ): string {
		if ( 'sc_icon' !== $column ) {
			return $content;
		}
		$meta  = self::get( $term_id );
		$style = '' !== $meta['color'] ? ' style="color:' . esc_attr( $meta['color'] ) . '"' : '';
		return '<span' . $style . '>' . self::icon_html( $meta['icon'] ) . '</span>';
	}
}
