<?php
/**
 * Read-only abilities (WordPress Abilities API, since 6.9) for AI agents and the MCP adapter:
 *
 * - support-captain/search-knowledge-base: published articles, same visibility as the site search.
 * - support-captain/get-ticket:            status and conversation of one ticket the current user
 *                                           may see (agent, or the customer's own account).
 *
 * Both are exposed in the REST API and marked public for the MCP adapter. Writing abilities
 * (create ticket, reply, change status) belong to Support Captain Pro (`support.ai`).
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Integrations;

use SupportCaptain\Install\Capabilities;
use SupportCaptain\KnowledgeBase\Search;
use SupportCaptain\Plugin;
use SupportCaptain\Tickets\TicketService;

final class Abilities {

	public const CATEGORY = 'support-captain';

	public function __construct(
		private Search $search,
		private TicketService $service
	) {}

	public function register( Plugin $plugin ): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Support Captain', 'support-captain' ),
				'description' => __( 'Knowledge base and support tickets.', 'support-captain' ),
			)
		);
	}

	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$meta = array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'show_in_rest' => true,
			'mcp'          => array( 'public' => true ),
		);

		wp_register_ability(
			'support-captain/search-knowledge-base',
			array(
				'label'               => __( 'Search the knowledge base', 'support-captain' ),
				'description'         => __( 'Finds published help articles for a question or keywords. Returns title, URL, excerpt and category of the best matches.', 'support-captain' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'query' => array(
							'type'        => 'string',
							'description' => __( 'Search terms or the question of the customer.', 'support-captain' ),
							'minLength'   => 2,
							'maxLength'   => 200,
						),
						'limit' => array(
							'type'        => 'integer',
							'description' => __( 'Maximum number of articles (1–20).', 'support-captain' ),
							'minimum'     => 1,
							'maximum'     => 20,
							'default'     => 5,
						),
					),
					'required'             => array( 'query' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'       => array( 'type' => 'integer' ),
							'title'    => array( 'type' => 'string' ),
							'url'      => array( 'type' => 'string' ),
							'excerpt'  => array( 'type' => 'string' ),
							'category' => array( 'type' => 'string' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'search_kb' ),
				'permission_callback' => '__return_true', // Published articles are public.
				'meta'                => $meta,
			)
		);

		wp_register_ability(
			'support-captain/get-ticket',
			array(
				'label'               => __( 'Get a support ticket', 'support-captain' ),
				'description'         => __( 'Returns status, priority and, if requested, the conversation of a support ticket the current user may see. Internal notes are never included.', 'support-captain' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'ticket_id'        => array(
							'type'        => 'integer',
							'description' => __( 'Ticket ID (the number without "#").', 'support-captain' ),
							'minimum'     => 1,
						),
						'include_messages' => array(
							'type'        => 'boolean',
							'description' => __( 'Include the messages of the conversation.', 'support-captain' ),
							'default'     => false,
						),
					),
					'required'             => array( 'ticket_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'             => array( 'type' => 'integer' ),
						'number'         => array( 'type' => 'string' ),
						'subject'        => array( 'type' => 'string' ),
						'status'         => array( 'type' => 'string' ),
						'status_label'   => array( 'type' => 'string' ),
						'status_base'    => array( 'type' => 'string' ),
						'priority'       => array( 'type' => 'string' ),
						'last_reply_by'  => array( 'type' => 'string' ),
						'created_gmt'    => array( 'type' => 'string' ),
						'last_reply_gmt' => array( 'type' => 'string' ),
						'messages'       => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( $this, 'get_ticket' ),
				'permission_callback' => array( $this, 'can_get_ticket' ),
				'meta'                => $meta,
			)
		);
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return array<int,array<string,mixed>>
	 */
	public function search_kb( mixed $input = null ): array {
		$input = is_array( $input ) ? $input : array();
		$limit = max( 1, min( 20, (int) ( $input['limit'] ?? 5 ) ) );
		return $this->search->search( (string) ( $input['query'] ?? '' ), $limit, 'ability' );
	}

	/** @param array<string,mixed>|null $input */
	public function can_get_ticket( mixed $input = null ): bool {
		$id = is_array( $input ) ? (int) ( $input['ticket_id'] ?? 0 ) : 0;
		return $id > 0 && is_user_logged_in() && $this->service->user_can_view( $id, get_current_user_id() );
	}

	/**
	 * @param array<string,mixed>|null $input
	 * @return array<string,mixed>|\WP_Error
	 */
	public function get_ticket( mixed $input = null ): array|\WP_Error {
		$input  = is_array( $input ) ? $input : array();
		$id     = (int) ( $input['ticket_id'] ?? 0 );
		$ticket = $this->service->get( $id );
		if ( ! $ticket ) {
			return new \WP_Error( 'ticket_not_found', __( 'Ticket not found.', 'support-captain' ) );
		}
		$labels = \SupportCaptain\Tickets\TicketStatus::labels();
		$out    = array(
			'id'             => $ticket['id'],
			'number'         => $ticket['number'],
			'subject'        => $ticket['subject'],
			'status'         => $ticket['status'],
			'status_label'   => (string) ( $labels[ $ticket['status'] ] ?? $ticket['status'] ),
			'status_base'    => $ticket['status_base'],
			'priority'       => $ticket['priority'],
			'last_reply_by'  => $ticket['last_reply_by'],
			'created_gmt'    => $ticket['created_gmt'],
			'last_reply_gmt' => $ticket['last_reply_gmt'],
		);
		if ( current_user_can( Capabilities::HANDLE_TICKETS ) ) {
			$out['customer_name'] = $ticket['customer_name'];
		}
		if ( ! empty( $input['include_messages'] ) ) {
			$out['messages'] = array_map(
				static fn( array $m ): array => array(
					'author_type' => $m['author_type'],
					'body'        => $m['body'],
					'created_gmt' => $m['created_gmt'],
					'attachments' => array_map( static fn( array $f ): string => (string) $f['name'], (array) $m['attachments'] ),
				),
				$this->service->conversation( $id, false )
			);
		}
		return $out;
	}
}
