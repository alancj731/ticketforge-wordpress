<?php
/**
 * Ticket custom post type.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\PostType;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Security\Capabilities;

/**
 * Registers the `tf_ticket` post type.
 *
 * A ticket's title, description, author (the reporter), comments and revisions live in
 * wp_posts, so we get WordPress features for free. Structured fields that we filter and
 * sort on (status, priority, assignee...) live in our own indexed table, wp_tf_tickets.
 */
final class TicketPostType implements Hookable {

	public const POST_TYPE = 'tf_ticket';

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
	}

	/**
	 * Register the post type. Must run on `init`.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'              => [
					'name'               => __( 'Tickets', 'ticketforge' ),
					'singular_name'      => __( 'Ticket', 'ticketforge' ),
					'add_new_item'       => __( 'Create ticket', 'ticketforge' ),
					'edit_item'          => __( 'Edit ticket', 'ticketforge' ),
					'new_item'           => __( 'New ticket', 'ticketforge' ),
					'view_item'          => __( 'View ticket', 'ticketforge' ),
					'search_items'       => __( 'Search tickets', 'ticketforge' ),
					'not_found'          => __( 'No tickets found.', 'ticketforge' ),
					'not_found_in_trash' => __( 'No tickets found in Trash.', 'ticketforge' ),
					'all_items'          => __( 'All tickets', 'ticketforge' ),
					'menu_name'          => __( 'Ticketforge', 'ticketforge' ),
				],
				'description'         => __( 'Issues, tasks and stories tracked by Ticketforge.', 'ticketforge' ),
				'public'              => true,
				'exclude_from_search' => true,
				'show_in_nav_menus'   => false,
				// Our own REST API (ticketforge/v1) exposes tickets; the generic wp/v2 endpoint stays off.
				'show_in_rest'        => false,
				'menu_icon'           => 'dashicons-tickets-alt',
				'menu_position'       => 25,
				'supports'            => [ 'title', 'editor', 'author', 'comments', 'revisions' ],
				'has_archive'         => 'tickets',
				'rewrite'             => [
					'slug'       => 'tickets',
					'with_front' => false,
				],
				'delete_with_user'    => false,
				// Own capabilities (edit_tf_tickets...) instead of the generic post ones, so a
				// "Reporter" can file tickets without being able to write blog posts.
				'capability_type'     => [ 'tf_ticket', 'tf_tickets' ],
				'capabilities'        => [ 'create_posts' => Capabilities::TICKET_CAPS['create'] ],
				// Let WordPress translate meta caps (edit_post 42) into our primitive caps.
				'map_meta_cap'        => true,
			]
		);
	}
}
