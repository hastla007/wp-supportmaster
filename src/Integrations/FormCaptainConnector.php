<?php
/**
 * Connector object for Form Captain's registry (interface of Form Captain contract v1).
 * Loaded only when Form Captain is active, so the interface exists.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Integrations;

use FormCaptain\Integrations\ConnectorInterface;

final class FormCaptainConnector implements ConnectorInterface {

	public function __construct( private FormCaptain $integration ) {}

	public function key(): string {
		return FormCaptain::CONNECTOR;
	}

	public function label(): string {
		return __( 'Support Captain', 'support-captain' );
	}

	public function version(): string {
		return SUPPORT_CAPTAIN_VERSION;
	}

	public function contract(): string {
		return '1.0';
	}

	/** @return string[] */
	public function capabilities(): array {
		return array( FormCaptain::ACTION );
	}

	/** @return array{ok:bool,messages:string[]} */
	public function requirements(): array {
		return array(
			'ok'       => true,
			'messages' => array( __( 'Tickets are stored on this site by Support Captain. No data leaves the site.', 'support-captain' ) ),
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function settings_schema(): array {
		return array();
	}

	public function register_actions(): void {
		$this->integration->register_actions();
	}
}
