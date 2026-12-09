<?php
/**
 * Ticket list in the admin.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Admin;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\Support\Clock;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class TicketsListTable extends \WP_List_Table {

	/** @var array<string,int> */
	private array $counts = array();

	public function __construct( private TicketRepository $tickets ) {
		parent::__construct(
			array(
				'singular' => 'ticket',
				'plural'   => 'tickets',
				'ajax'     => false,
			)
		);
	}

	/** Current base status filter ('' = all except closed? no: all). */
	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'active';
		return in_array( $status, array_merge( array( 'active', 'all' ), array_keys( TicketStatus::all() ) ), true ) ? $status : 'active';
	}

	public function prepare_items(): void {
		$per_page = $this->get_items_per_page( 'support_captain_tickets_per_page', 20 );
		$status   = $this->current_status();
		$args     = array(
			'per_page' => $per_page,
			'page'     => $this->get_pagenum(),
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'last_reply_gmt',
			'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
			// phpcs:enable
		);
		if ( 'active' === $status ) {
			$args['status'] = array_merge( TicketStatus::keys_for_base( TicketStatus::OPEN ), TicketStatus::keys_for_base( TicketStatus::IN_PROGRESS ) );
		} elseif ( 'all' !== $status ) {
			$args['status'] = in_array( $status, TicketStatus::BASE, true ) ? TicketStatus::keys_for_base( $status ) : array( $status );
		}
		/**
		 * Query arguments of the admin ticket list (Pro: "assigned to me", department filter).
		 *
		 * @param array<string,mixed> $args
		 */
		$args         = (array) apply_filters( 'support_captain_admin_ticket_query_v1', $args );
		$result       = $this->tickets->query( $args );
		$this->items  = $result['items'];
		$this->counts = TicketCounts::by_status( $this->tickets, 'list', $args );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'subject' );
	}

	/** @return array<string,string> */
	public function get_columns(): array {
		$columns = array(
			'cb'             => '<input type="checkbox">',
			'subject'        => __( 'Ticket', 'support-captain' ),
			'customer'       => __( 'Customer', 'support-captain' ),
			'status'         => __( 'Status', 'support-captain' ),
			'priority'       => __( 'Priority', 'support-captain' ),
			'last_reply_gmt' => __( 'Last activity', 'support-captain' ),
		);
		/**
		 * Columns of the admin ticket list (Pro: assignee, SLA).
		 *
		 * @param array<string,string> $columns
		 */
		return (array) apply_filters( 'support_captain_admin_ticket_columns_v1', $columns );
	}

	/** @return array<string,array{0:string,1:bool}> */
	protected function get_sortable_columns(): array {
		return array(
			'subject'        => array( 'id', true ),
			'status'         => array( 'status', false ),
			'priority'       => array( 'priority', false ),
			'last_reply_gmt' => array( 'last_reply_gmt', true ),
		);
	}

	/** @return array<string,string> */
	protected function get_views(): array {
		$current = $this->current_status();
		$base    = admin_url( 'admin.php?page=' . Menu::TICKETS );
		$sum     = static function ( array $keys, array $counts ): int {
			$n = 0;
			foreach ( $keys as $k ) {
				$n += $counts[ $k ] ?? 0;
			}
			return $n;
		};
		$views   = array(
			'active' => array( __( 'Active', 'support-captain' ), $sum( array_merge( TicketStatus::keys_for_base( TicketStatus::OPEN ), TicketStatus::keys_for_base( TicketStatus::IN_PROGRESS ) ), $this->counts ) ),
		);
		foreach ( TicketStatus::all() as $key => $def ) {
			$views[ $key ] = array( $def['label'], $this->counts[ $key ] ?? 0 );
		}
		$views['all'] = array( __( 'All', 'support-captain' ), array_sum( $this->counts ) );
		$out          = array();
		foreach ( $views as $key => $view ) {
			$out[ $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( add_query_arg( 'status', $key, $base ) ),
				$current === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $view[0] ),
				esc_html( number_format_i18n( $view[1] ) )
			);
		}
		return $out;
	}

	/** @return array<string,string> */
	protected function get_bulk_actions(): array {
		$actions = array();
		foreach ( TicketStatus::labels() as $key => $label ) {
			/* translators: %s: status */
			$actions[ 'status_' . $key ] = sprintf( __( 'Set status: %s', 'support-captain' ), $label );
		}
		if ( current_user_can( Capabilities::DELETE_TICKETS ) ) {
			$actions['delete'] = __( 'Delete permanently', 'support-captain' );
		}
		return $actions;
	}

	/** @param array<string,mixed> $item */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="ticket_ids[]" value="' . (int) $item['id'] . '">';
	}

	/** @param array<string,mixed> $item */
	protected function column_subject( array $item ): string {
		$url     = admin_url( 'admin.php?page=' . Menu::TICKETS . '&ticket=' . (int) $item['id'] );
		$waiting = 'customer' === $item['last_reply_by'] && ! TicketStatus::is_closed( (string) $item['status'] );
		$out     = sprintf(
			'<strong><a class="row-title" href="%1$s">%2$s %3$s</a></strong>',
			esc_url( $url ),
			esc_html( TicketService::number( (int) $item['id'] ) ),
			esc_html( (string) $item['subject'] )
		);
		if ( $waiting ) {
			$out .= ' <span class="sc-badge">' . esc_html__( 'Waiting for answer', 'support-captain' ) . '</span>';
		}
		if ( 'form_captain' === $item['source'] ) {
			$out .= ' <span class="sc-badge sc-badge--muted">Form Captain</span>';
		}
		return $out . $this->row_actions( array( 'view' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open', 'support-captain' ) . '</a>' ) );
	}

	/** @param array<string,mixed> $item */
	protected function column_customer( array $item ): string {
		$name = '' !== $item['customer_name'] ? $item['customer_name'] : $item['customer_email'];
		return esc_html( (string) $name ) . '<br><span class="sc-muted">' . esc_html( (string) $item['customer_email'] ) . '</span>';
	}

	/** @param array<string,mixed> $item */
	protected function column_status( array $item ): string {
		$status = (string) $item['status'];
		return '<span class="sc-status sc-status--' . esc_attr( TicketStatus::base( $status ) ) . ' sc-status-key--' . esc_attr( $status ) . '">' . esc_html( TicketStatus::label( $status ) ) . '</span>';
	}

	/** @param array<string,mixed> $item */
	protected function column_priority( array $item ): string {
		return '<span class="sc-priority sc-priority--' . esc_attr( (string) $item['priority'] ) . '">' . esc_html( TicketStatus::priority_label( (string) $item['priority'] ) ) . '</span>';
	}

	/** @param array<string,mixed> $item */
	protected function column_last_reply_gmt( array $item ): string {
		$ts = (int) strtotime( $item['last_reply_gmt'] . ' UTC' );
		/* translators: %s: human time difference */
		return '<span title="' . esc_attr( Clock::display( (string) $item['last_reply_gmt'] ) ) . '">' . esc_html( sprintf( __( '%s ago', 'support-captain' ), human_time_diff( $ts, time() ) ) ) . '</span>';
	}

	/**
	 * @param array<string,mixed> $item
	 * @param string              $column_name
	 */
	protected function column_default( $item, $column_name ): string {
		/**
		 * Content of an add-on column.
		 *
		 * @param string              $html
		 * @param string              $column
		 * @param array<string,mixed> $item Ticket row.
		 */
		return (string) apply_filters( 'support_captain_admin_ticket_column_v1', '', $column_name, $item );
	}

	/**
	 * Above and below the list (Pro: filter by assignee and department).
	 *
	 * @param string $which 'top' or 'bottom'.
	 */
	protected function extra_tablenav( $which ): void {
		/**
		 * Above and below the admin ticket list, next to the bulk actions (Pro: filter links).
		 *
		 * @param string $which 'top' or 'bottom'.
		 */
		do_action( 'support_captain_admin_ticket_list_nav_v1', (string) $which );
	}

	public function no_items(): void {
		esc_html_e( 'No tickets found.', 'support-captain' );
	}
}
