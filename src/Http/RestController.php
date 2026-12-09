<?php
/**
 * REST API `support-captain/v1` (docs/spec/api-v1.md, section REST).
 *
 * - GET  /kb/search?q=…&limit=…        public live search
 * - GET  /tickets                       agents: all (filters), customers: own
 * - POST /tickets                       logged-in customers and agents (guests use the portal form)
 * - GET  /tickets/{id}                  agent, owner, or guest with ?key=
 * - POST /tickets/{id}/replies          agent, owner, or guest with key
 * - POST /tickets/{id}/status           agents only
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Http;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\KnowledgeBase\Search;
use SupportCaptain\Plugin;
use SupportCaptain\Support\RateLimiter;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\TicketRepository;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class RestController {

	public const NS = 'support-captain/v1';

	public function __construct(
		private TicketService $service,
		private TicketRepository $tickets,
		private Search $search
	) {}

	public function register( Plugin $plugin ): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			self::NS,
			'/kb/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'kb_search' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'limit'  => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
						'maximum' => 20,
					),
					'origin' => array(
						'type'    => 'string',
						'default' => 'rest',
						'enum'    => array( 'rest', 'search', 'deflection' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/tickets',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_tickets' ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'status'   => array( 'type' => 'string' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_ticket' ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'subject'  => array(
							'type'     => 'string',
							'required' => true,
						),
						'message'  => array(
							'type'     => 'string',
							'required' => true,
						),
						'priority' => array( 'type' => 'string' ),
						'email'    => array( 'type' => 'string' ),
						'name'     => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/tickets/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_ticket' ),
				'permission_callback' => array( $this, 'can_access' ),
			)
		);
		register_rest_route(
			self::NS,
			'/tickets/(?P<id>\d+)/replies',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_reply' ),
				'permission_callback' => array( $this, 'can_access' ),
				'args'                => array(
					'message'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'internal' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/tickets/(?P<id>\d+)/status',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_status' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::HANDLE_TICKETS ),
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	public function kb_search( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RateLimiter::hit( 'kb_search', 120, MINUTE_IN_SECONDS ) ) {
			return new \WP_REST_Response( array( 'code' => 'rate_limited' ), 429 );
		}
		$results  = $this->search->search( (string) $request['q'], (int) $request['limit'], (string) $request['origin'] );
		$response = new \WP_REST_Response(
			array(
				'results'  => $results,
				'more_url' => add_query_arg(
					array(
						's'         => rawurlencode( (string) $request['q'] ),
						'post_type' => \SupportCaptain\KnowledgeBase\PostTypes::POST_TYPE,
					),
					home_url( '/' )
				),
			)
		);
		$response->header( 'Cache-Control', 'public, max-age=60' );
		return $response;
	}

	public function list_tickets( \WP_REST_Request $request ): \WP_REST_Response {
		$args   = array(
			'search'   => (string) ( $request['search'] ?? '' ),
			'page'     => (int) $request['page'],
			'per_page' => (int) $request['per_page'],
		);
		$status = (string) ( $request['status'] ?? '' );
		if ( in_array( $status, TicketStatus::BASE, true ) ) {
			$args['status'] = TicketStatus::keys_for_base( $status );
		} elseif ( '' !== $status && TicketStatus::exists( $status ) ) {
			$args['status'] = array( $status );
		}
		if ( ! current_user_can( Capabilities::HANDLE_TICKETS ) ) {
			$args['customer_user_id'] = get_current_user_id();
		} else {
			/** This filter is documented in src/Admin/TicketsListTable.php */
			$args = (array) apply_filters( 'support_captain_admin_ticket_query_v1', $args );
		}
		$result   = $this->tickets->query( $args );
		$response = new \WP_REST_Response( array_map( array( $this->service, 'dto' ), $result['items'] ) );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $result['total'] / max( 1, $args['per_page'] ) ) );
		return $response;
	}

	public function create_ticket( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$agent = current_user_can( Capabilities::HANDLE_TICKETS );
		$input = array(
			'subject'  => (string) $request['subject'],
			'message'  => (string) $request['message'],
			'priority' => (string) ( $request['priority'] ?? '' ),
			'source'   => 'api',
			'user_id'  => get_current_user_id(),
		);
		// Agents may open a ticket on behalf of a customer (e-mail and name of the customer).
		if ( $agent && ! empty( $request['email'] ) ) {
			$input['user_id'] = 0;
			$input['email']   = (string) $request['email'];
			$input['name']    = (string) ( $request['name'] ?? '' );
			$customer         = get_user_by( 'email', sanitize_email( (string) $request['email'] ) );
			if ( $customer ) {
				$input['user_id'] = (int) $customer->ID;
			}
		}
		$input['files'] = Attachments::normalize( $request->get_file_params()['files'] ?? null );
		$result         = $this->service->create( $input );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return new \WP_REST_Response( $result['ticket'], 201 );
	}

	public function get_ticket( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id     = (int) $request['id'];
		$ticket = $this->service->get( $id );
		if ( ! $ticket ) {
			return new \WP_Error( 'ticket_not_found', __( 'Ticket not found.', 'support-captain' ), array( 'status' => 404 ) );
		}
		$agent              = $this->service->agent_can_view( $id, get_current_user_id() );
		$ticket['messages'] = $this->service->conversation( $id, $agent );
		return new \WP_REST_Response( $ticket );
	}

	public function add_reply( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id    = (int) $request['id'];
		$agent = $this->service->agent_can_view( $id, get_current_user_id() );
		if ( ! $agent && ! is_user_logged_in() && ! RateLimiter::hit( 'reply', 30 ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many messages in a short time. Please try again later.', 'support-captain' ), array( 'status' => 429 ) );
		}
		$result = $this->service->reply(
			$id,
			(string) $request['message'],
			$agent ? 'agent' : 'customer',
			get_current_user_id() ?: null,
			$agent && (bool) $request['internal'],
			Attachments::normalize( $request->get_file_params()['files'] ?? null )
		);
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'ticket_not_found' === $result->get_error_code() ? 404 : 400 ) );
			return $result;
		}
		return new \WP_REST_Response( $result, 201 );
	}

	public function set_status( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! $this->service->agent_can_view( (int) $request['id'], get_current_user_id() ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to do this.', 'support-captain' ), array( 'status' => 403 ) );
		}
		$result = $this->service->change_status( (int) $request['id'], sanitize_key( (string) $request['status'] ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'ticket_not_found' === $result->get_error_code() ? 404 : 400 ) );
			return $result;
		}
		return new \WP_REST_Response( $this->service->get( (int) $request['id'] ) );
	}

	/** Agent, owner, or guest with the magic link key (?key=… or header X-Support-Captain-Key). */
	public function can_access( \WP_REST_Request $request ): bool {
		$id      = (int) $request['id'];
		$user_id = get_current_user_id();
		if ( $user_id && $this->service->user_can_view( $id, $user_id ) ) {
			return true;
		}
		$key = (string) ( $request->get_header( 'X-Support-Captain-Key' ) ?? '' );
		if ( '' === $key ) {
			$key = (string) ( $request->get_param( 'key' ) ?? '' );
		}
		return $this->service->key_matches( $id, sanitize_text_field( $key ) );
	}
}
