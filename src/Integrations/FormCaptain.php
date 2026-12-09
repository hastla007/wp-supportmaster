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
 * Free: basic mapping (e-mail, name, subject, message, priority) for any number of forms
 * (decision E-S1: no artificial limits in the core). Support Captain Pro adds custom field
 * mapping, attachments, conditional routing (filter support_captain_ticket_routing_v1) and
 * KB deflection in Form Captain forms.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Integrations;

use SupportCaptain\Plugin;
use SupportCaptain\Tickets\Attachments;
use SupportCaptain\Tickets\TicketService;
use SupportCaptain\Tickets\TicketStatus;

final class FormCaptain {

	public const CONNECTOR = 'support';
	public const ACTION    = 'support.create_ticket';

	/** Lowest Form Captain contract with the connector registry. */
	public const MIN_CONTRACT = '1.0.0';

	public function __construct( private TicketService $service, private Attachments $attachments ) {}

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
				'settings'  => $this->settings(),
				'mapping'   => $this->mapping(),
				'events'    => array( 'entry_created' ),
			),
			array( $this, 'create_ticket' )
		);
	}

	/** @return array<int,array<string,mixed>> */
	private function settings(): array {
		$settings = array(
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
		);
		/**
		 * Settings of the action "Create support ticket" per form (Pro: routing rules, attachments,
		 * article suggestions). Keys of the core (priority, default_subject) stay; the values arrive
		 * in support_captain_form_ticket_input_v1 as $job['settings'].
		 *
		 * @param array<int,array<string,mixed>> $settings Form Captain setting definitions.
		 */
		$extra = apply_filters( 'support_captain_form_action_settings_v1', $settings );
		if ( ! is_array( $extra ) ) {
			return $settings;
		}
		$keys = array();
		$out  = array();
		foreach ( $extra as $setting ) {
			$key = is_array( $setting ) ? (string) ( $setting['key'] ?? '' ) : '';
			if ( '' === $key || isset( $keys[ $key ] ) ) {
				continue;
			}
			$keys[ $key ] = true;
			$out[]        = $setting;
		}
		foreach ( $settings as $core ) {
			if ( ! isset( $keys[ $core['key'] ] ) ) {
				$out[] = $core;
			}
		}
		return $out;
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
		$fixed = array(
			'email'      => $email,
			// Only link to an account when the address belongs to it; the customer sees the ticket after login.
			'user_id'    => $user ? (int) $user->ID : 0,
			'source'     => 'form_captain',
			'source_ref' => $key,
			'form_id'    => $form_id,
			'entry_id'   => (int) ( $job['entry_id'] ?? 0 ),
		);
		$input = array(
			'subject'  => $subject,
			'message'  => (string) $values['message'],
			'name'     => (string) ( $values['name'] ?? '' ),
			'priority' => $priority,
			'fields'   => $values,
		) + $fixed;
		/**
		 * Input of the new ticket from a Form Captain job, before it is created (Pro: ticket meta
		 * from custom fields, uploaded files). E-mail, account, source, idempotency key, form and
		 * entry stay as the core set them. `files` are local files (`name`, `path`); files that break
		 * the attachment rules are left out one by one, so the ticket is still created. Not called in
		 * test mode.
		 *
		 * @param array<string,mixed> $input Input for support_captain_create_ticket_v1() (keys subject,
		 *                                   message, name, priority, department, fields, meta, files, …).
		 * @param array<string,mixed> $job   The Form Captain job (form_id, entry_id, settings, values, …).
		 */
		$filtered = apply_filters( 'support_captain_form_ticket_input_v1', $input, $job );
		if ( is_array( $filtered ) ) {
			$input = array_merge( $filtered, $fixed );
		}
		if ( isset( $input['files'] ) ) {
			$input['files'] = $this->attachments->filter_valid( is_array( $input['files'] ) ? $this->local_files( $input['files'] ) : array(), ! $user );
		}

		$result = $this->service->create( $input );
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
	 * Only local files (`name`, `path`) are accepted from the input filter, never HTTP upload entries.
	 *
	 * @param array<int|string,mixed> $files
	 * @return array<int,array{name:string,path:string}>
	 */
	private function local_files( array $files ): array {
		$out = array();
		foreach ( $files as $file ) {
			if ( is_array( $file ) && isset( $file['path'] ) && is_string( $file['path'] ) && '' !== $file['path'] ) {
				$out[] = array(
					'name' => (string) ( $file['name'] ?? '' ),
					'path' => $file['path'],
				);
			}
		}
		return $out;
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

	/**
	 * Forms that have created tickets, with their ticket count (newest first).
	 *
	 * @return array<int,int> form_id => ticket count
	 */
	public function forms_with_tickets(): array {
		global $wpdb;
		$table = \SupportCaptain\Database\Tables::name( \SupportCaptain\Database\Tables::TICKETS );
		$rows  = $wpdb->get_results( "SELECT form_id, COUNT(*) AS n, MAX(id) AS last_id FROM {$table} WHERE form_id IS NOT NULL AND form_id > 0 GROUP BY form_id ORDER BY last_id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['form_id'] ] = (int) $row['n'];
		}
		return $out;
	}
}
