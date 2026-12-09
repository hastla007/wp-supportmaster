<?php
/**
 * Site settings (docs/spec/einstellungen.md).
 *
 * Rule S2 of the suite: business policy is a setting with a safe default and a filter; the filter
 * wins, then the core clamps the value to its allowed range. Technical values stay constants.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Settings;

final class Settings {

	public const OPTION = 'support_captain_settings';

	/** @var array<string,mixed>|null */
	private static ?array $cache = null;

	/**
	 * Defaults. Types follow the default value.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			// Tickets.
			'portal_page_id'           => 0,
			'allow_guest_tickets'      => true,
			'guest_rate_limit'         => 5,
			'default_priority'         => 'normal',
			'allow_customer_close'     => true,
			'reopen_on_customer_reply' => true,
			'woo_account_tab'          => true,
			// Attachments.
			'attachments_enabled'      => true,
			'attachments_guests'       => true,
			'attachment_max_mb'        => 5,
			'attachment_max_files'     => 3,
			'attachment_types'         => 'jpg,jpeg,png,gif,webp,pdf,txt,log,csv,zip,doc,docx,xls,xlsx,odt,ods',
			// Mails.
			'notify_email'             => '',
			'mail_from_name'           => '',
			'notify_admin_new'         => true,
			'notify_admin_reply'       => true,
			'notify_customer_new'      => true,
			'notify_customer_reply'    => true,
			// Incoming e-mail (one mailbox, decision E-S2).
			'mail_in_enabled'          => false,
			'mail_in_address'          => '',
			'mail_in_host'             => '',
			'mail_in_port'             => 993,
			'mail_in_encryption'       => 'ssl',
			'mail_in_user'             => '',
			'mail_in_password'         => '',
			'mail_in_folder'           => 'INBOX',
			'mail_in_after'            => 'seen',
			'mail_in_move_folder'      => '',
			'mail_in_interval'         => 5,
			'mail_in_max'              => 20,
			'mail_in_rate_limit'       => 10,
			// Knowledge base.
			'kb_slug'                  => 'knowledgebase',
			'kb_per_page'              => 10,
			'kb_live_search'           => true,
			'kb_search_limit'          => 6,
			'kb_show_counts'           => true,
			'kb_schema'                => true,
			// General.
			'show_pro_hints'           => true,
			'remove_data_on_uninstall' => false,
		);
	}

	/** Allowed ranges for numbers: key => [min, max]. */
	private const RANGES = array(
		'guest_rate_limit'     => array( 1, 100 ),
		'attachment_max_mb'    => array( 1, 64 ),
		'attachment_max_files' => array( 1, 10 ),
		'kb_per_page'          => array( 1, 100 ),
		'kb_search_limit'      => array( 1, 20 ),
		'mail_in_port'         => array( 1, 65535 ),
		'mail_in_interval'     => array( 1, 60 ),
		'mail_in_max'          => array( 1, 100 ),
		'mail_in_rate_limit'   => array( 1, 100 ),
	);

	/** Allowed values of choice settings: key => [values]; the first is the fallback. */
	private const CHOICES = array(
		'mail_in_encryption' => array( 'ssl', 'tls', 'none' ),
		'mail_in_after'      => array( 'seen', 'move' ),
	);

	public static function ensure_defaults(): void {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			add_option( self::OPTION, self::defaults(), '', true );
			return;
		}
		$merged = array_merge( self::defaults(), $stored );
		if ( $merged !== $stored ) {
			update_option( self::OPTION, $merged, true );
		}
		self::$cache = null;
	}

	/** @return array<string,mixed> */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * One value after the filter `support_captain_setting_{key}_v1` and the range check.
	 */
	public static function get( string $key ): mixed {
		$all      = self::all();
		$defaults = self::defaults();
		$value    = $all[ $key ] ?? ( $defaults[ $key ] ?? null );
		/**
		 * Filters one setting (rule S2: the filter wins over the stored value).
		 *
		 * @param mixed $value Stored value or default.
		 */
		$value = apply_filters( "support_captain_setting_{$key}_v1", $value );
		return self::clamp( $key, $value );
	}

	public static function bool( string $key ): bool {
		return (bool) self::get( $key );
	}

	public static function int( string $key ): int {
		return (int) self::get( $key );
	}

	public static function string( string $key ): string {
		$value = self::get( $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Saves sanitized values (unknown keys are dropped).
	 *
	 * @param array<string,mixed> $input
	 * @param string[]|null       $only  Keys of the submitted settings tab (missing checkboxes there become false).
	 */
	public static function update( array $input, ?array $only = null ): void {
		$clean = self::sanitize( $input, $only );
		update_option( self::OPTION, array_merge( self::all(), $clean ), true );
		self::$cache = null;
	}

	/**
	 * @param array<string,mixed> $input
	 * @param string[]|null       $only
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input, ?array $only = null ): array {
		$out      = array();
		$defaults = self::defaults();
		if ( null !== $only ) {
			$defaults = array_intersect_key( $defaults, array_flip( $only ) );
		}
		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $input ) ) {
				if ( is_bool( $default ) ) {
					$out[ $key ] = false; // Unchecked checkbox.
				}
				continue;
			}
			$raw = $input[ $key ];
			if ( 'mail_in_password' === $key ) {
				// Never sanitized as text (any character is allowed), stored encrypted; empty keeps the old one.
				$raw = is_scalar( $raw ) ? trim( (string) $raw, "\r\n" ) : '';
				if ( '' !== $raw ) {
					$out[ $key ] = \SupportCaptain\Mail\Secret::is_encrypted( $raw ) ? $raw : \SupportCaptain\Mail\Secret::encrypt( $raw );
				}
				continue;
			}
			if ( is_bool( $default ) ) {
				$out[ $key ] = ! empty( $raw );
			} elseif ( is_int( $default ) ) {
				$out[ $key ] = (int) self::clamp( $key, absint( is_scalar( $raw ) ? $raw : 0 ) );
			} else {
				$out[ $key ] = sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' );
			}
		}
		if ( isset( $out['notify_email'] ) && '' !== $out['notify_email'] ) {
			$emails              = array_filter( array_map( 'trim', explode( ',', $out['notify_email'] ) ), 'is_email' );
			$out['notify_email'] = implode( ', ', $emails );
		}
		if ( isset( $out['attachment_types'] ) ) {
			$exts                    = array_filter( array_map( 'sanitize_key', explode( ',', strtolower( $out['attachment_types'] ) ) ) );
			$out['attachment_types'] = implode( ',', array_unique( $exts ) );
		}
		if ( isset( $out['kb_slug'] ) ) {
			$slug           = trim( (string) preg_replace( '#[^a-z0-9\-/]#', '', strtolower( $out['kb_slug'] ) ), '/' );
			$out['kb_slug'] = '' !== $slug ? $slug : 'knowledgebase';
		}
		foreach ( self::CHOICES as $key => $choices ) {
			if ( isset( $out[ $key ] ) && ! in_array( $out[ $key ], $choices, true ) ) {
				$out[ $key ] = $choices[0];
			}
		}
		if ( isset( $out['mail_in_address'] ) && '' !== $out['mail_in_address'] ) {
			$out['mail_in_address'] = is_email( $out['mail_in_address'] ) ? sanitize_email( $out['mail_in_address'] ) : '';
		}
		if ( isset( $out['mail_in_host'] ) ) {
			$out['mail_in_host'] = strtolower( (string) preg_replace( '/[^A-Za-z0-9.\-:\[\]]/', '', $out['mail_in_host'] ) );
		}
		if ( isset( $out['default_priority'] ) && ! array_key_exists( $out['default_priority'], \SupportCaptain\Tickets\TicketStatus::priorities() ) ) {
			$out['default_priority'] = 'normal';
		}
		return $out;
	}

	private static function clamp( string $key, mixed $value ): mixed {
		if ( isset( self::RANGES[ $key ] ) ) {
			[ $min, $max ] = self::RANGES[ $key ];
			return max( $min, min( $max, (int) $value ) );
		}
		if ( isset( self::CHOICES[ $key ] ) && ! in_array( $value, self::CHOICES[ $key ], true ) ) {
			return self::CHOICES[ $key ][0];
		}
		return $value;
	}

	/** For tests and after saving. */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Pro hint lines (decision S1 of the suite): plain grey text at the end of a settings tab,
	 * no disabled input and no feature code in the core. Support Captain Pro removes a line by
	 * reporting its ID through `support_captain_settings_covered_hints_v1`.
	 *
	 * @return array<string,array{tab:string,label:string,text:string}>
	 */
	public static function pro_hints(): array {
		return array(
			'custom_statuses' => array(
				'tab'   => 'tickets',
				'label' => __( 'Custom statuses and priorities', 'support-captain' ),
				'text'  => __( 'Define your own ticket statuses and priorities with colors.', 'support-captain' ),
			),
			'assignment'      => array(
				'tab'   => 'tickets',
				'label' => __( 'Assignment to agents and teams', 'support-captain' ),
				'text'  => __( 'Assign tickets to agents or teams, with collision detection when two agents open the same ticket.', 'support-captain' ),
			),
			'internal_notes'  => array(
				'tab'   => 'tickets',
				'label' => __( 'Internal notes', 'support-captain' ),
				'text'  => __( 'Notes on a ticket that only agents see.', 'support-captain' ),
			),
			'saved_replies'   => array(
				'tab'   => 'tickets',
				'label' => __( 'Placeholders in saved replies', 'support-captain' ),
				'text'  => __( 'Saved replies with placeholders such as the customer name or ticket number, sorted in folders.', 'support-captain' ),
			),
			'auto_close'      => array(
				'tab'   => 'tickets',
				'label' => __( 'Auto-close', 'support-captain' ),
				'text'  => __( 'Close tickets automatically after a number of days without a customer reply.', 'support-captain' ),
			),
			'sla'             => array(
				'tab'   => 'tickets',
				'label' => __( 'SLA and escalation', 'support-captain' ),
				'text'  => __( 'Response time targets per priority with escalation and agent performance reports.', 'support-captain' ),
			),
			'ai_drafts'       => array(
				'tab'   => 'tickets',
				'label' => __( 'AI reply drafts', 'support-captain' ),
				'text'  => __( 'Draft an answer from your own knowledge base articles; the agent reviews it before sending.', 'support-captain' ),
			),
			'email_piping'    => array(
				'tab'   => 'inbox',
				'label' => __( 'More mailboxes and OAuth', 'support-captain' ),
				'text'  => __( 'Several mailboxes (e.g. one per department) and sign-in to Gmail and Microsoft 365 with OAuth instead of a password.', 'support-captain' ),
			),
			'kb_ratings'      => array(
				'tab'   => 'kb',
				'label' => __( 'Article ratings', 'support-captain' ),
				'text'  => __( '"Was this helpful?" buttons with statistics per article.', 'support-captain' ),
			),
			'kb_toc'          => array(
				'tab'   => 'kb',
				'label' => __( 'Table of contents', 'support-captain' ),
				'text'  => __( 'Automatic table of contents from the headings of long articles.', 'support-captain' ),
			),
			'kb_private'      => array(
				'tab'   => 'kb',
				'label' => __( 'Internal and private articles', 'support-captain' ),
				'text'  => __( 'Articles only for logged-in users or selected roles.', 'support-captain' ),
			),
			'kb_gaps'         => array(
				'tab'   => 'kb',
				'label' => __( 'Content gaps', 'support-captain' ),
				'text'  => __( 'Report of search terms without results, so you know which articles are missing.', 'support-captain' ),
			),
			'form_unlimited'  => array(
				'tab'   => 'forms',
				'label' => __( 'Custom fields and file uploads', 'support-captain' ),
				'text'  => __( 'Map any Form Captain field to the ticket, including file uploads.', 'support-captain' ),
			),
			'form_routing'    => array(
				'tab'   => 'forms',
				'label' => __( 'Conditional routing', 'support-captain' ),
				'text'  => __( 'Set priority, department or agent from the answers of the form.', 'support-captain' ),
			),
			'kb_deflection'   => array(
				'tab'   => 'forms',
				'label' => __( 'Smart KB deflection', 'support-captain' ),
				'text'  => __( 'Suggest matching articles while the customer types the subject, before the ticket is sent.', 'support-captain' ),
			),
		);
	}

	/**
	 * Hint lines still to show for a tab.
	 *
	 * @return array<string,array{tab:string,label:string,text:string}>
	 */
	public static function visible_pro_hints( string $tab ): array {
		if ( ! self::bool( 'show_pro_hints' ) ) {
			return array();
		}
		/**
		 * IDs of Pro hint lines an active add-on covers (it offers the real setting).
		 *
		 * @param string[] $hint_ids Default empty.
		 */
		$covered = apply_filters( 'support_captain_settings_covered_hints_v1', array() );
		$covered = is_array( $covered ) ? array_map( 'strval', $covered ) : array();
		return array_filter(
			self::pro_hints(),
			static fn( array $hint, string $id ): bool => $tab === $hint['tab'] && ! in_array( $id, $covered, true ),
			ARRAY_FILTER_USE_BOTH
		);
	}
}
