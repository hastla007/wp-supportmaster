<?php
/**
 * Plugin kernel: lazy service container and module registration (same pattern as Form Captain).
 *
 * Modules are classes with a public `register( Plugin $plugin ): void` method.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain;

use SupportCaptain\Install\Activator;

final class Plugin {

	private static ?Plugin $instance = null;

	/** @var array<string,callable(Plugin):object> */
	private array $factories = array();

	/** @var array<string,object> */
	private array $services = array();

	/** Module classes registered on boot, in order. */
	private const MODULES = array(
		Database\MetaTable::class,
		KnowledgeBase\PostTypes::class,
		KnowledgeBase\CategoryMeta::class,
		KnowledgeBase\Templates::class,
		KnowledgeBase\StructuredData::class,
		Frontend\Assets::class,
		Frontend\Shortcodes::class,
		Frontend\Blocks::class,
		Frontend\Portal::class,
		Frontend\FileDownload::class,
		Http\RestController::class,
		Admin\Menu::class,
		Admin\TicketsPage::class,
		Admin\SettingsPage::class,
		Admin\ImportPage::class,
		Admin\AdminAssets::class,
		Tickets\Notifier::class,
		Tickets\SavedReplies::class,
		Mail\Inbox::class,
		Privacy\PrivacyIntegration::class,
		Integrations\FormCaptain::class,
		Integrations\WooCommerce::class,
		Integrations\Abilities::class,
		Integrations\SuiteEvents::class,
	);

	public static function boot(): void {
		if ( null !== self::$instance && self::$instance->booted ) {
			return;
		}
		self::$instance         = self::$instance ?? new self();
		self::$instance->booted = true;
		self::$instance->init();
	}

	private bool $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** For tests. */
	public static function reset(): void {
		self::$instance = null;
	}

	private function init(): void {
		add_action(
			'init',
			static function (): void {
				load_plugin_textdomain( 'support-captain', false, dirname( plugin_basename( SUPPORT_CAPTAIN_FILE ) ) . '/languages' );
			},
			1
		);
		Activator::maybe_upgrade();
		foreach ( self::MODULES as $module ) {
			if ( class_exists( $module ) ) {
				$this->get( $module )->register( $this );
			}
		}
		add_action(
			'plugins_loaded',
			static function (): void {
				/**
				 * Support Captain is ready. Add-ons (Support Captain Pro, connectors) register here.
				 *
				 * @param string $contract_version SUPPORT_CAPTAIN_CONTRACT_VERSION
				 */
				do_action( 'support_captain_loaded_v1', SUPPORT_CAPTAIN_CONTRACT_VERSION );
			},
			20
		);
	}

	/**
	 * @param callable(Plugin):object $factory
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->services[ $id ] );
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function get( string $id ): object {
		if ( ! isset( $this->services[ $id ] ) ) {
			if ( isset( $this->factories[ $id ] ) ) {
				$this->services[ $id ] = ( $this->factories[ $id ] )( $this );
			} elseif ( class_exists( $id ) ) {
				$this->services[ $id ] = $this->autowire( $id );
			} else {
				throw new \InvalidArgumentException( 'Unknown service ' . $id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
		return $this->services[ $id ];
	}

	/** Constructor autowiring for class-typed parameters. */
	private function autowire( string $class ): object {
		$ref  = new \ReflectionClass( $class );
		$ctor = $ref->getConstructor();
		if ( null === $ctor ) {
			return new $class();
		}
		$args = array();
		foreach ( $ctor->getParameters() as $param ) {
			$type = $param->getType();
			$dep  = $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : '';
			if ( '' !== $dep && ( class_exists( $dep ) || interface_exists( $dep ) ) ) {
				$args[] = self::class === $dep ? $this : $this->get( $dep );
			} elseif ( $param->isDefaultValueAvailable() ) {
				$args[] = $param->getDefaultValue();
			} else {
				throw new \InvalidArgumentException( 'Cannot autowire ' . $class ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
		return $ref->newInstanceArgs( $args );
	}
}
