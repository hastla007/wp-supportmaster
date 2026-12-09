<?php
/**
 * Saved replies (core: plain reusable texts; Support Captain Pro adds placeholders and folders).
 *
 * Stored as the private post type `sc_saved_reply` (title + plain text). Agents pick one above the
 * reply box of a ticket; a small script inserts the text at the cursor. Before the texts reach the
 * page they pass `support_captain_saved_reply_text_v1` with the ticket, so an add-on can replace
 * placeholders such as {customer_name} for that ticket.
 *
 * @package SupportCaptain
 */

declare(strict_types=1);

namespace SupportCaptain\Tickets;

use SupportCaptain\Admin\Menu;
use SupportCaptain\Install\Capabilities;
use SupportCaptain\Plugin;

final class SavedReplies {

	public const POST_TYPE = 'sc_saved_reply';

	public function register( Plugin $plugin ): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'add_meta_boxes_' . self::POST_TYPE, array( $this, 'meta_box' ) );
		add_action( 'support_captain_admin_reply_tools_v1', array( $this, 'picker' ), 5 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ), 10, 2 );
	}

	public function register_post_type(): void {
		$cap = Capabilities::HANDLE_TICKETS;
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'               => __( 'Saved replies', 'support-captain' ),
					'singular_name'      => __( 'Saved reply', 'support-captain' ),
					'add_new'            => __( 'Add saved reply', 'support-captain' ),
					'add_new_item'       => __( 'Add saved reply', 'support-captain' ),
					'edit_item'          => __( 'Edit saved reply', 'support-captain' ),
					'new_item'           => __( 'New saved reply', 'support-captain' ),
					'search_items'       => __( 'Search saved replies', 'support-captain' ),
					'not_found'          => __( 'No saved replies yet.', 'support-captain' ),
					'not_found_in_trash' => __( 'No saved replies in the trash.', 'support-captain' ),
					'all_items'          => __( 'Saved replies', 'support-captain' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false, // Linked from the Support Captain menu (Menu::categories()).
				'show_in_rest'    => false,
				'supports'        => array( 'title' ),
				'map_meta_cap'    => false,
				'capability_type' => self::POST_TYPE,
				'capabilities'    => array(
					'edit_post'              => $cap,
					'read_post'              => $cap,
					'delete_post'            => $cap,
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'publish_posts'          => $cap,
					'read_private_posts'     => $cap,
					'delete_posts'           => $cap,
					'delete_others_posts'    => $cap,
					'delete_published_posts' => $cap,
					'edit_published_posts'   => $cap,
					'create_posts'           => $cap,
					'read'                   => $cap,
				),
				'rewrite'         => false,
				'query_var'       => false,
			)
		);
	}

	/** Plain text box; the field name "content" makes core save it as post_content. */
	public function meta_box(): void {
		add_meta_box(
			'sc-saved-reply-text',
			__( 'Text', 'support-captain' ),
			static function ( \WP_Post $post ): void {
				printf(
					'<textarea name="content" rows="12" class="large-text" aria-label="%1$s">%2$s</textarea><p class="description">%3$s</p>',
					esc_attr__( 'Text', 'support-captain' ),
					esc_textarea( $post->post_content ),
					esc_html__( 'Plain text. Links are made clickable and line breaks are kept.', 'support-captain' )
				);
			},
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Published saved replies, already passed through the text filter for the ticket.
	 *
	 * @param array<string,mixed> $ticket Ticket DTO.
	 * @return array<int,array{id:int,title:string,text:string,group?:string}>
	 */
	public function for_ticket( array $ticket ): array {
		$posts = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- a select list, bounded.
				'orderby'          => 'title',
				'order'            => 'ASC',
				'suppress_filters' => false,
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			/**
			 * Text of a saved reply for one ticket (Pro: placeholders).
			 *
			 * @param string              $text   Plain text.
			 * @param \WP_Post            $reply  The saved reply.
			 * @param array<string,mixed> $ticket Ticket DTO.
			 */
			$text  = (string) apply_filters( 'support_captain_saved_reply_text_v1', sanitize_textarea_field( $post->post_content ), $post, $ticket );
			$out[] = array(
				'id'    => (int) $post->ID,
				'title' => get_the_title( $post ),
				'text'  => $text,
			);
		}
		/**
		 * Saved replies offered for one ticket (Pro: folders as `group`, macros).
		 * Entries keep `id`, `title`, `text`; an optional `group` (string) makes an optgroup.
		 *
		 * @param array<int,array{id:int,title:string,text:string,group?:string}> $replies
		 * @param array<string,mixed>                                           $ticket Ticket DTO.
		 */
		$filtered = apply_filters( 'support_captain_saved_replies_v1', $out, $ticket );
		if ( ! is_array( $filtered ) ) {
			return $out;
		}
		$clean = array();
		foreach ( $filtered as $reply ) {
			if ( ! is_array( $reply ) || empty( $reply['id'] ) ) {
				continue;
			}
			$clean[] = array(
				'id'    => (int) $reply['id'],
				'title' => (string) ( $reply['title'] ?? '' ),
				'text'  => (string) ( $reply['text'] ?? '' ),
				'group' => (string) ( $reply['group'] ?? '' ),
			);
		}
		return $clean;
	}

	/** @param array<string,mixed> $ticket */
	public function picker( array $ticket ): void {
		if ( ! current_user_can( Capabilities::HANDLE_TICKETS ) ) {
			return;
		}
		$replies = $this->for_ticket( $ticket );
		echo '<p class="sc-saved-replies">';
		if ( array() === $replies ) {
			printf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'post-new.php?post_type=' . self::POST_TYPE ) ),
				esc_html__( 'Create saved replies for answers you write often', 'support-captain' )
			);
		} else {
			echo '<label for="sc-saved-reply">' . esc_html__( 'Insert saved reply', 'support-captain' ) . '</label> ';
			echo '<select id="sc-saved-reply" data-sc-saved-reply data-target="sc-reply"><option value="">' . esc_html__( '— select —', 'support-captain' ) . '</option>';
			$group = '';
			foreach ( $replies as $reply ) {
				$reply_group = (string) ( $reply['group'] ?? '' );
				if ( $reply_group !== $group ) {
					echo '' !== $group ? '</optgroup>' : '';
					echo '' !== $reply_group ? '<optgroup label="' . esc_attr( $reply_group ) . '">' : '';
					$group = $reply_group;
				}
				printf( '<option value="%1$d" data-text="%2$s">%3$s</option>', (int) $reply['id'], esc_attr( $reply['text'] ), esc_html( $reply['title'] ) );
			}
			echo '' !== $group ? '</optgroup>' : '';
			echo '</select> <a href="' . esc_url( admin_url( 'edit.php?post_type=' . self::POST_TYPE ) ) . '">' . esc_html__( 'Manage', 'support-captain' ) . '</a>';
		}
		echo '</p>';
	}

	public function assets( string $hook ): void {
		if ( ! str_contains( $hook, Menu::TICKETS ) ) {
			return;
		}
		wp_enqueue_script( 'support-captain-saved-replies', SUPPORT_CAPTAIN_URL . 'assets/js/saved-replies.js', array(), SUPPORT_CAPTAIN_VERSION, array( 'in_footer' => true ) );
	}

	public function parent_file( string $parent_file ): string {
		global $current_screen;
		return $current_screen && self::POST_TYPE === $current_screen->post_type ? Menu::SLUG : $parent_file;
	}

	public function submenu_file( ?string $submenu_file, string $parent_file ): ?string {
		global $current_screen;
		return $current_screen && self::POST_TYPE === $current_screen->post_type ? 'edit.php?post_type=' . self::POST_TYPE : $submenu_file;
	}
}
