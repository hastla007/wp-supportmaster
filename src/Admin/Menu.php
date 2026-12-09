<?php
/**
 * Admin menu "Support Captain": dashboard, tickets, knowledge base articles and categories,
 * settings. The article list comes from the post type (show_in_menu), Pro adds its pages
 * through the action `support_captain_admin_menu_built_v1`.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Install\Activator;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\KnowledgeBase\PostTypes;
use SupportCaptain\Plugin;

final class Menu {

	public const SLUG     = 'support-captain';
	public const TICKETS  = 'support-captain-tickets';
	public const SETTINGS = 'support-captain-settings';

	/** @var array<string,string> slug => hook suffix */
	private array $hooks = array();

	public function __construct( private DashboardPage $dashboard ) {}

	public function register( Plugin $plugin ): void {
		add_action( 'admin_menu', array( $this, 'build' ), 9 );
		add_action( 'admin_menu', array( $this, 'categories' ), 20 );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
	}

	/** Capability to see the menu: agents, settings managers and article authors. */
	public static function menu_capability(): ?string {
		foreach ( array( Capabilities::HANDLE_TICKETS, Capabilities::MANAGE_SETTINGS, 'edit_posts' ) as $cap ) {
			if ( current_user_can( $cap ) ) {
				return $cap;
			}
		}
		return null;
	}

	public function build(): void {
		$cap = self::menu_capability();
		if ( null === $cap ) {
			return;
		}
		$dashboard                 = array( $this->dashboard, 'render' );
		$this->hooks[ self::SLUG ] = (string) add_menu_page(
			__( 'Support Captain', 'support-captain' ),
			__( 'Support Captain', 'support-captain' ),
			$cap,
			self::SLUG,
			$dashboard,
			'dashicons-sos',
			27
		);
		$this->hooks[ self::SLUG ] = (string) add_submenu_page( self::SLUG, __( 'Dashboard ‹ Support Captain', 'support-captain' ), __( 'Dashboard', 'support-captain' ), $cap, self::SLUG, $dashboard );

		$open  = $this->open_count();
		$label = __( 'Tickets', 'support-captain' );
		if ( $open > 0 ) {
			$label .= ' <span class="awaiting-mod count-' . (int) $open . '"><span class="pending-count">' . esc_html( number_format_i18n( $open ) ) . '</span></span>';
		}
		$this->hooks[ self::TICKETS ] = (string) add_submenu_page(
			self::SLUG,
			__( 'Tickets ‹ Support Captain', 'support-captain' ),
			$label,
			Capabilities::HANDLE_TICKETS,
			self::TICKETS,
			static function (): void {
				Plugin::instance()->get( TicketsPage::class )->render();
			}
		);
	}

	/** Categories and settings after the post type added "Articles". */
	public function categories(): void {
		if ( null === self::menu_capability() ) {
			return;
		}
		add_submenu_page(
			self::SLUG,
			__( 'KB categories', 'support-captain' ),
			__( 'KB categories', 'support-captain' ),
			'manage_categories',
			'edit-tags.php?taxonomy=' . PostTypes::TAXONOMY . '&post_type=' . PostTypes::POST_TYPE
		);
		add_submenu_page(
			self::SLUG,
			__( 'Saved replies', 'support-captain' ),
			__( 'Saved replies', 'support-captain' ),
			Capabilities::HANDLE_TICKETS,
			'edit.php?post_type=' . \SupportCaptain\Tickets\SavedReplies::POST_TYPE
		);
		$this->hooks[ self::SETTINGS ] = (string) add_submenu_page(
			self::SLUG,
			__( 'Settings ‹ Support Captain', 'support-captain' ),
			__( 'Settings', 'support-captain' ),
			Capabilities::MANAGE_SETTINGS,
			self::SETTINGS,
			static function (): void {
				Plugin::instance()->get( SettingsPage::class )->render();
			}
		);
		/**
		 * The menu is built; add-ons add their submenu pages below this parent slug.
		 *
		 * @param string $parent_slug
		 */
		do_action( 'support_captain_admin_menu_built_v1', self::SLUG );
	}

	/** @return array<string,string> */
	public function hooks(): array {
		return $this->hooks;
	}

	public function parent_file( string $parent_file ): string {
		global $current_screen;
		if ( $current_screen && PostTypes::TAXONOMY === $current_screen->taxonomy ) {
			return self::SLUG;
		}
		return $parent_file;
	}

	public function submenu_file( ?string $submenu_file, string $parent_file ): ?string {
		global $current_screen;
		if ( $current_screen && PostTypes::TAXONOMY === $current_screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=' . PostTypes::TAXONOMY . '&post_type=' . PostTypes::POST_TYPE;
		}
		return $submenu_file;
	}

	private function open_count(): int {
		if ( ! current_user_can( Capabilities::HANDLE_TICKETS ) ) {
			return 0;
		}
		$args = TicketCounts::args( 'menu' );
		// One cache entry per set of arguments: add-ons may count per agent.
		$key    = 'open_count_' . md5( (string) wp_json_encode( $args ) );
		$cached = wp_cache_get( $key, 'support_captain' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		$counts = Plugin::instance()->get( \SupportCaptain\Tickets\TicketRepository::class )->count_by_status( $args );
		$open   = 0;
		foreach ( \SupportCaptain\Tickets\TicketStatus::keys_for_base( \SupportCaptain\Tickets\TicketStatus::OPEN ) as $status ) {
			$open += $counts[ $status ] ?? 0;
		}
		wp_cache_set( $key, $open, 'support_captain', 60 );
		return $open;
	}

	/** After activation: once to the dashboard with the setup checklist. */
	public function maybe_redirect(): void {
		if ( ! get_option( Activator::REDIRECT_OPTION ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( wp_doing_ajax() || wp_doing_cron() || is_network_admin() || isset( $_GET['activate-multi'] ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			delete_option( Activator::REDIRECT_OPTION );
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		delete_option( Activator::REDIRECT_OPTION );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}
