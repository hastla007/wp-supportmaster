<?php
/**
 * Capability registry (docs/spec/rechte.md).
 *
 * Knowledge base articles are a normal post type (capability_type `post`), so editors write
 * articles with their usual rights. Tickets have their own capabilities.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Install;

final class Capabilities {

	/** Read, answer and change the status of tickets (support agents). */
	public const HANDLE_TICKETS = 'support_captain_handle_tickets';
	/** Delete tickets permanently. */
	public const DELETE_TICKETS = 'support_captain_delete_tickets';
	/** Settings of Support Captain. */
	public const MANAGE_SETTINGS = 'support_captain_manage_settings';

	public const ALL = array(
		self::HANDLE_TICKETS,
		self::DELETE_TICKETS,
		self::MANAGE_SETTINGS,
	);

	/** Role for support staff without other admin rights. */
	public const AGENT_ROLE = 'support_captain_agent';

	/** Grants all capabilities to administrators and creates the agent role. Idempotent. */
	public static function install(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::ALL as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		if ( null === get_role( self::AGENT_ROLE ) ) {
			add_role(
				self::AGENT_ROLE,
				__( 'Support agent', 'support-captain' ),
				array(
					'read'               => true,
					'edit_posts'         => true,
					'upload_files'       => true,
					self::HANDLE_TICKETS => true,
				)
			);
		}
	}

	public static function uninstall(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::ALL as $cap ) {
				$role->remove_cap( $cap );
			}
		}
		remove_role( self::AGENT_ROLE );
	}

	/** @return array<string,string> */
	public static function labels(): array {
		return array(
			self::HANDLE_TICKETS  => __( 'Handle tickets', 'support-captain' ),
			self::DELETE_TICKETS  => __( 'Delete tickets', 'support-captain' ),
			self::MANAGE_SETTINGS => __( 'Manage settings', 'support-captain' ),
		);
	}

	public static function current_user_has_any(): bool {
		foreach ( self::ALL as $cap ) {
			if ( current_user_can( $cap ) ) {
				return true;
			}
		}
		return false;
	}
}
