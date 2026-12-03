<?php
/**
 * Keeps custom tables in sync with posts.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\PostType;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Repository\ActivityRepository;
use Ticketforge\Repository\TicketRepository;

/**
 * When WordPress deletes a ticket post (from anywhere: wp-admin, WP-CLI, our service),
 * remove its rows from our custom tables too. Foreign keys can't do this for us because
 * WordPress's own tables don't declare any.
 */
final class TicketLifecycle implements Hookable {

	/**
	 * Create the module.
	 *
	 * @param TicketRepository   $tickets  Ticket storage.
	 * @param ActivityRepository $activity Activity storage.
	 */
	public function __construct(
		private readonly TicketRepository $tickets,
		private readonly ActivityRepository $activity,
	) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'deleted_post', [ $this, 'on_deleted_post' ], 10, 2 );
	}

	/**
	 * Clean up after a deleted ticket.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post object (null on very old WordPress versions).
	 */
	public function on_deleted_post( int $post_id, ?\WP_Post $post = null ): void {
		if ( null === $post || TicketPostType::POST_TYPE !== $post->post_type ) {
			return;
		}
		$this->tickets->delete( $post_id );
		$this->activity->delete_for_ticket( $post_id );
	}
}
