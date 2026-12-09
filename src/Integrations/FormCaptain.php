<?php
/**
 * Form Captain integration: registers the connector "support" with the form action
 * `support.create_ticket` through Form Captain's public contract v1 only
 * (filter form_captain_connectors_v1, form_captain_register_action_v1()).
 *
 * Form Captain stays the owner of forms and entries; Support Captain reads nothing from its
 * tables. The action receives only mapped, validated values in the Form Captain worker and
 * creates the ticket idempotently (source_ref = Form Captain's idempotency key).
 *
 * Free: basic mapping (e-mail, name, subject, message, priority) for a limited number of
 * forms (filter `support_captain_linked_forms_limit_v1`, default 1; 0 = unlimited). Support
 * Captain Pro lifts the limit, adds custom field mapping, attachments, conditional routing
 * (filter support_captain_ticket_routing_v1) and KB deflection in Form Captain forms.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Integrations;

use SupportCaptain\Plugin;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class FormCaptain {

	public const CONNECTOR = 'support';
	public const ACTION    = 'support.create_ticket';
	public const OPTION    = 'support_captain_linked_forms';

	/** Lowest Form Captain contract with the connector registry. */
	public const MIN_CONTRACT = '1.0.0';

	public function __construct( private TicketService $service ) {}

	public function register( Plugin $plugin ): void {
		add_action( 'form_captain_loaded_v1', array( $this, 'boot' ) );
		add_action( 'form_captain_entry_deleted_v1', array( $this, 'entry_deleted' ), 10, 3 );
	}

	/** True when a compatible Form Captain is active. */
	public static function available(): bool {
		if ( ! function_exists( 'form_captain_contract_version' ) || ! interface_exists( '\FormCaptain\Integrations\ConnectorInterface' ) ) {
			return false;
		}
		$contract = (string) form_captain_contract_version();
		return 1 === (int) $contract && version_compare( $contract, self::MIN_CONTRACT, '>=' );
	}

	public function boot( string $contract = '' ): void {
		if ( ! self::available() ) {
			return;
		}
		if ( ! has_filter( 'form_captain_connectors_v1', array( $this, 'add_connector' ) ) ) {
			add_filter( 'form_captain_connectors_v1', array( $this, 'add_connector' ) );
		}
	}

	/**
	 * @param array<string,object> $connectors
	 * @return array<string,object>
	 */
	public function add_connector( array $connectors ): array {
		return $connectors + array( self::CONNECTOR => new FormCaptainConnector( $this ) );
	}

	/** Called by FormCaptainConnector::register_actions(). */
	public function register_actions(): void {
		form_captain_register_action_v1(
			self::ACTION,
			array(
				'label'     => __( 'Create support ticket', 'support-captain' ),
				'version'   => SUPPORT_CAPTAIN_VERSION,
				'contract'  => '^1.0',
				'connector' => self::CONNECTOR,
				'settings'  => array(
					array(
						'key'     => 'priority',
						'type'    => 'select',
						'label'   => __( 'Priority (when not mapped)', 'support-captain' ),
						'options' => TicketStatus::priorities(),
						'default' => 'normal',
					),
					array(
						'key'     => 'default_subject',
						'type'    => 'text',
						'label'   => __( 'Subject when the form has no subject field', 'support-captain' ),
						'default' => '',
					),
				),
				'mapping'   => $this->mapping(),
				'events'    => array( 'entry_created' ),
			),
			array( $this, 'create_ticket' )
		);
	}

	/** @return array<int,array<string,mixed>> */
	private function mapping(): array {
		$mapping = array(
			array(
				'key'      => 'email',
				'label'    => __( 'E-mail', 'support-captain' ),
				'types'    => array( 'email' ),
				'required' => true,
			),
			array(
				'key'   => 'name',
				'label' => __( 'Name', 'support-captain' ),
				'types' => array( 'text' ),
			),
			array(
				'key'   => 'subject',
				'label' => __( 'Subject', 'support-captain' ),
				'types' => array( 'text', 'select', 'radio' ),
			),
			array(
				'key'      => 'message',
				'label'    => __( 'Message', 'support-captain' ),
				'types'    => array( 'textarea', 'text' ),
				'required' => true,
			),
			array(
				'key'   => 'priority',
				'label' => __( 'Priority (field values low, normal, high)', 'support-captain' ),
				'types' => array( 'select', 'radio' ),
			),
		);
		/**
		 * Mapping fields of the action "Create support ticket" (Pro: department, custom fields, uploads).
		 * Extra keys arrive in support_captain_ticket_routing_v1 as $input['fields'].
		 *
		 * @param array<int,array<string,mixed>> $mapping
		 */
		return (array) apply_filters( 'support_captain_form_mapping_v1', $mapping );
	}

	/**
	 * Action callback (Form Captain contract v1 job). Runs in Form Captain's worker.
	 *
	 * @param array<string,mixed> $job
	 * @return array{status:string,code:string,message:string,remote_id?:string}
	 */
	public function create_ticket( array $job ): array {
		$values   = is_array( $job['values'] ?? null ) ? $job['values'] : array();
		$settings = is_array( $job['settings'] ?? null ) ? $job['settings'] : array();
		$form_id  = (int) ( $job['form_id'] ?? 0 );
		$key      = (string) ( $job['idempotency_key'] ?? '' );

		if ( ! is_email( (string) ( $values['email'] ?? '' ) ) || '' === trim( (string) ( $values['message'] ?? '' ) ) ) {
			return array(
				'status'  => 'fail',
				'code'    => 'invalid_input',
				'message' => 'E-mail or message missing.',
			);
		}
		if ( ! empty( $job['test_mode'] ) ) {
			return array(
				'status'  => 'success',
				'code'    => 'test_ok',
				'message' => 'Test mode – no ticket created.',
			);
		}
		if ( '' === $key ) {
			return array(
				'status'  => 'fail',
				'code'    => 'missing_idempotency_key',
				'message' => 'No idempotency key.',
			);
		}
		if ( ! $this->link( $form_id ) ) {
			return array(
				'status'  => 'fail',
				'code'    => 'form_limit_reached',
				'message' => 'This form is not linked to Support Captain. Unlink another form or use Support Captain Pro.',
			);
		}

		$subject = trim( (string) ( $values['subject'] ?? '' ) );
		if ( '' === $subject ) {
			$fallback = trim( (string) ( $settings['default_subject'] ?? '' ) );
			$subject  = '' !== $fallback ? $fallback : wp_trim_words( (string) $values['message'], 8, '…' );
		}
		$priority = sanitize_key( (string) ( $values['priority'] ?? '' ) );
		if ( ! array_key_exists( $priority, TicketStatus::priorities() ) ) {
			$priority = sanitize_key( (string) ( $settings['priority'] ?? 'normal' ) );
		}
		$email = sanitize_email( (string) $values['email'] );
		$user  = get_user_by( 'email', $email );

		$result = $this->service->create(
			array(
				'subject'    => $subject,
				'message'    => (string) $values['message'],
				'email'      => $email,
				'name'       => (string) ( $values['name'] ?? '' ),
				// Only link to an account when the address belongs to it; the customer sees the ticket after login.
				'user_id'    => $user ? (int) $user->ID : 0,
				'priority'   => $priority,
				'source'     => 'form_captain',
				'source_ref' => $key,
				'form_id'    => $form_id,
				'entry_id'   => (int) ( $job['entry_id'] ?? 0 ),
				'fields'     => $values,
			)
		);
		if ( is_wp_error( $result ) ) {
			return array(
				'status'  => 'storage_failed' === $result->get_error_code() ? 'retry' : 'fail',
				'code'    => (string) $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
		}
		return array(
			'status'    => 'success',
			'code'      => $result['created'] ? 'created' : 'already_created',
			'message'   => '',
			'remote_id' => (string) $result['ticket']['id'],
		);
	}

	/**
	 * When Form Captain deletes or anonymizes an entry, the ticket keeps its conversation
	 * (the ticket is its own record), but the link to the entry is removed.
	 */
	public function entry_deleted( int $entry_id, int $form_id, string $reason ): void {
		global $wpdb;
		$table = \SupportCaptain\Database\Tables::name( \SupportCaptain\Database\Tables::TICKETS );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET entry_id = NULL WHERE entry_id = %d AND form_id = %d", $entry_id, $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// ---------------------------------------------------------------------
	// Linked forms (limit of the free version)
	// ---------------------------------------------------------------------

	/** Maximum number of linked forms; 0 = unlimited. */
	public function form_limit(): int {
		/**
		 * Number of Form Captain forms that may create tickets. 0 = unlimited (Support Captain Pro).
		 *
		 * @param int $limit Default 1.
		 */
		return max( 0, (int) apply_filters( 'support_captain_linked_forms_limit_v1', 1 ) );
	}

	/** @return int[] */
	public function linked_forms(): array {
		$ids = get_option( self::OPTION, array() );
		return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
	}

	/** Links the form if allowed. True when the form may create tickets. */
	public function link( int $form_id ): bool {
		$limit  = $this->form_limit();
		$linked = $this->linked_forms();
		if ( in_array( $form_id, $linked, true ) ) {
			return true;
		}
		if ( 0 !== $limit && count( $linked ) >= $limit ) {
			return false;
		}
		$linked[] = $form_id;
		update_option( self::OPTION, $linked, false );
		return true;
	}

	public function unlink( int $form_id ): void {
		update_option( self::OPTION, array_values( array_diff( $this->linked_forms(), array( $form_id ) ) ), false );
	}
}
