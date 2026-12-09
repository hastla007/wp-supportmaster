<?php
/**
 * WooCommerce (core part): the ticket portal as the tab "Support" in "My account", a link from
 * orders to a new ticket and an order field in the new ticket form.
 *
 * Only public WooCommerce functions are used (wc_get_orders(), wc_get_order(), account endpoints),
 * so the integration works with HPOS and the legacy order storage. The order context in the admin
 * (Customer 360: orders, totals, refunds) belongs to Support Captain Pro.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Integrations;

use SupportCaptain\Frontend\Assets;
use SupportCaptain\Frontend\Portal;
use SupportCaptain\Plugin;
use SupportCaptain\Settings\Settings;

final class WooCommerce {

	/** Ticket meta key of the linked order. */
	public const META_ORDER = 'wc_order_id';

	public function __construct( private Portal $portal ) {}

	public static function available(): bool {
		return function_exists( 'WC' ) && function_exists( 'wc_get_orders' );
	}

	public function register( Plugin $plugin ): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_action( 'woocommerce_loaded', array( $this, 'boot' ) );
		if ( did_action( 'woocommerce_loaded' ) ) {
			$this->boot();
		}
	}

	public function declare_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SUPPORT_CAPTAIN_FILE, true );
		}
	}

	public function boot(): void {
		static $booted = false;
		if ( $booted ) {
			return;
		}
		$booted = true;
		add_action( 'support_captain_portal_new_fields_v1', array( $this, 'order_field' ) );
		add_filter( 'support_captain_portal_ticket_input_v1', array( $this, 'order_input' ) );
		add_action( 'support_captain_admin_ticket_sidebar_v1', array( $this, 'admin_order_box' ), 5 );
		if ( ! Settings::bool( 'woo_account_tab' ) ) {
			return;
		}
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . $this->endpoint() . '_title', array( $this, 'title' ) );
		add_action( 'woocommerce_account_' . $this->endpoint() . '_endpoint', array( $this, 'tab_content' ) );
		add_filter( 'support_captain_portal_base_url_v1', array( $this, 'base_url' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'order_action' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details_link' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 100 );
	}

	/** New endpoints need fresh rewrite rules once (e.g. Support Captain activated before WooCommerce). */
	public function maybe_flush(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( is_array( $rules ) && '' !== (string) get_option( 'permalink_structure' ) && ! str_contains( implode( ' ', array_keys( $rules ) ), $this->endpoint() ) ) {
			update_option( \SupportCaptain\KnowledgeBase\PostTypes::FLUSH_OPTION, 1, false );
		}
	}

	/** Endpoint slug of the tab (filter `support_captain_woo_endpoint_v1`). */
	public function endpoint(): string {
		$slug = sanitize_title( (string) apply_filters( 'support_captain_woo_endpoint_v1', 'support-tickets' ) );
		return '' !== $slug ? $slug : 'support-tickets';
	}

	/**
	 * @param array<string,string> $vars
	 * @return array<string,string>
	 */
	public function query_vars( array $vars ): array {
		$vars[ $this->endpoint() ] = $this->endpoint();
		return $vars;
	}

	/**
	 * Inserts "Support" before "Log out".
	 *
	 * @param array<string,string> $items
	 * @return array<string,string>
	 */
	public function menu_item( array $items ): array {
		$label  = __( 'Support', 'support-captain' );
		$out    = array();
		$placed = false;
		foreach ( $items as $key => $item ) {
			if ( 'customer-logout' === $key && ! $placed ) {
				$out[ $this->endpoint() ] = $label;
				$placed                   = true;
			}
			$out[ $key ] = $item;
		}
		if ( ! $placed ) {
			$out[ $this->endpoint() ] = $label;
		}
		return $out;
	}

	public function title(): string {
		return __( 'Support', 'support-captain' );
	}

	public function tab_content(): void {
		Assets::enqueue();
		echo $this->portal->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- templates escape their output.
	}

	public function base_url( string $url ): string {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( $this->endpoint() ) ) {
			return (string) wc_get_account_endpoint_url( $this->endpoint() );
		}
		return $url;
	}

	/** URL of the new ticket form for an order. */
	public function new_ticket_url( int $order_id ): string {
		return add_query_arg(
			array(
				'sc_view'  => 'new',
				'sc_order' => $order_id,
			),
			(string) wc_get_account_endpoint_url( $this->endpoint() )
		);
	}

	/**
	 * Button "Get help" in the order list of "My account".
	 *
	 * @param array<string,array{url:string,name:string}> $actions
	 * @return array<string,array{url:string,name:string}>
	 */
	public function order_action( array $actions, \WC_Order $order ): array {
		$actions['support_captain'] = array(
			'url'        => $this->new_ticket_url( (int) $order->get_id() ),
			'name'       => __( 'Get help', 'support-captain' ),
			/* translators: %s: order number */
			'aria-label' => sprintf( __( 'Get help with order %s', 'support-captain' ), $order->get_order_number() ),
		);
		return $actions;
	}

	public function order_details_link( \WC_Order $order ): void {
		if ( ! is_account_page() || (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}
		printf(
			'<p class="sc-woo-help"><a class="button" href="%1$s">%2$s</a></p>',
			esc_url( $this->new_ticket_url( (int) $order->get_id() ) ),
			esc_html__( 'Get help with this order', 'support-captain' )
		);
	}

	/**
	 * Recent orders of the current customer for the order field.
	 *
	 * @return array<int,string> order ID => label
	 */
	public function customer_orders( int $user_id ): array {
		if ( ! $user_id || ! self::available() ) {
			return array();
		}
		/**
		 * Number of recent orders offered in the new ticket form.
		 *
		 * @param int $limit
		 */
		$limit  = max( 1, min( 100, (int) apply_filters( 'support_captain_woo_order_choices_v1', 20 ) ) );
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => $limit,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'type'        => 'shop_order',
			)
		);
		$out    = array();
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$date = $order->get_date_created();
			/* translators: 1: order number, 2: date, 3: order total */
			$out[ (int) $order->get_id() ] = sprintf( __( 'Order %1$s from %2$s (%3$s)', 'support-captain' ), $order->get_order_number(), $date ? $date->date_i18n( get_option( 'date_format' ) ) : '', wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) );
		}
		return $out;
	}

	/** @param array<string,mixed> $args Portal template args. */
	public function order_field( array $args ): void {
		$orders = $this->customer_orders( get_current_user_id() );
		if ( array() === $orders ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- preselection only; the value is checked on submit.
		$selected = isset( $_POST['sc_order'] ) ? absint( $_POST['sc_order'] ) : ( isset( $_GET['sc_order'] ) ? absint( $_GET['sc_order'] ) : 0 );
		// phpcs:enable
		echo '<p class="sc-field sc-field--order"><label for="sc-order">' . esc_html__( 'Related order', 'support-captain' ) . '</label>';
		echo '<select id="sc-order" name="sc_order"><option value="0">' . esc_html__( '— none —', 'support-captain' ) . '</option>';
		foreach ( $orders as $id => $label ) {
			printf( '<option value="%1$d" %2$s>%3$s</option>', (int) $id, selected( $selected, $id, false ), esc_html( $label ) );
		}
		echo '</select></p>';
	}

	/**
	 * Adds the order to a portal ticket after checking that it belongs to the customer.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function order_input( mixed $input ): mixed {
		if ( ! is_array( $input ) ) {
			return $input;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the portal verified its nonce before this filter.
		$order_id = isset( $_POST['sc_order'] ) ? absint( $_POST['sc_order'] ) : 0;
		$user_id  = (int) ( $input['user_id'] ?? 0 );
		if ( ! $order_id || ! $user_id || ! self::available() ) {
			return $input;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== $user_id ) {
			return $input; // Silently ignore foreign orders.
		}
		$input['meta']                     = is_array( $input['meta'] ?? null ) ? $input['meta'] : array();
		$input['meta'][ self::META_ORDER ] = (string) $order->get_id();
		return $input;
	}

	/** @param array<string,mixed> $ticket */
	public function admin_order_box( array $ticket ): void {
		$order_id = (int) support_captain_get_ticket_meta_v1( (int) $ticket['id'], self::META_ORDER );
		if ( ! $order_id || ! self::available() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		echo '<div class="sc-panel"><h2>' . esc_html__( 'Order', 'support-captain' ) . '</h2>';
		if ( $order instanceof \WC_Order ) {
			printf(
				'<p><a href="%1$s">%2$s</a> – %3$s<br>%4$s</p>',
				esc_url( $order->get_edit_order_url() ),
				/* translators: %s: order number */
				esc_html( sprintf( __( 'Order %s', 'support-captain' ), $order->get_order_number() ) ),
				esc_html( wc_get_order_status_name( $order->get_status() ) ),
				wp_kses_post( $order->get_formatted_order_total() )
			);
		} else {
			/* translators: %d: order ID */
			echo '<p>' . esc_html( sprintf( __( 'Order %d no longer exists.', 'support-captain' ), $order_id ) ) . '</p>';
		}
		echo '</div>';
	}
}
