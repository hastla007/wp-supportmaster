<?php
/**
 * Templates with theme overrides.
 *
 * A theme overrides a template by copying it from `support-captain/templates/` into
 * `<theme>/support-captain/` (same relative path), e.g. `support-captain/kb/single.php`.
 * The filter `support_captain_template_v1` can point to any other readable file.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Support;

final class Template {

	public const THEME_DIR = 'support-captain/';

	public static function locate( string $name ): string {
		$name  = ltrim( str_replace( '..', '', $name ), '/' );
		$theme = locate_template( array( self::THEME_DIR . $name ) );
		$file  = '' !== $theme ? $theme : SUPPORT_CAPTAIN_DIR . 'templates/' . $name;
		/**
		 * Path of a template file.
		 *
		 * @param string $file Absolute path.
		 * @param string $name Relative template name, e.g. "kb/single.php".
		 */
		$file = (string) apply_filters( 'support_captain_template_v1', $file, $name );
		return is_readable( $file ) ? $file : '';
	}

	/**
	 * Renders a template into a string.
	 *
	 * @param array<string,mixed> $vars Available in the template as $args.
	 */
	public static function render( string $name, array $vars = array() ): string {
		$file = self::locate( $name );
		if ( '' === $file ) {
			return '';
		}
		ob_start();
		( static function ( string $__file, array $args ): void {
			include $__file;
		} )( $file, $vars );
		return (string) ob_get_clean();
	}

	/**
	 * Prints a template. Templates escape their own output.
	 *
	 * @param array<string,mixed> $vars Available in the template as $args.
	 */
	public static function output( string $name, array $vars = array() ): void {
		echo self::render( $name, $vars ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside the template.
	}

	/**
	 * Page header for full-page templates: classic and block themes.
	 *
	 * Block themes: like core's template canvas, the page body (header part, content, footer
	 * part) is rendered before wp_head(). Blocks enqueue their styles and script modules while
	 * they render; wp_head() then prints them together with the import map (e.g.
	 * "@wordpress/interactivity" for the navigation block). Template::footer() prints it all.
	 */
	public static function header(): void {
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			ob_start();
			echo '<div class="wp-site-blocks">';
			block_template_part( 'header' );
			return;
		}
		get_header();
	}

	public static function footer(): void {
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			block_template_part( 'footer' );
			echo '</div>';
			$body = (string) ob_get_clean();
			?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
			<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
			<?php
			wp_body_open();
			echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered above by the templates and blocks, which escape their output.
			wp_footer();
			echo '</body></html>';
			return;
		}
		get_footer();
	}
}
