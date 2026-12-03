<?php
/**
 * Watching tickets.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Service;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\Ticket;
use Ticketforge\Repository\WatcherRepository;

/**
 * Watchers are notified when a ticket moves or gets a comment.
 *
 * People involved in a ticket start watching it automatically (Jira does the same): the
 * reporter, whoever it is assigned to, and anyone who comments. Anyone can unwatch.
 */
final class WatchService implements Hookable {

	/**
	 * Create the service.
	 *
	 * @param WatcherRepository $watchers Storage.
	 */
	public function __construct( private readonly WatcherRepository $watchers ) {
	}

	/**
	 * Attach the auto-watch rules. Priority 5: before notification jobs are queued (20),
	 * so a brand-new assignee is already a watcher.
	 */
	public function register_hooks(): void {
		add_action( 'ticketforge/ticket/created', [ $this, 'on_created' ], 5 );
		add_action( 'ticketforge/ticket/assigned', [ $this, 'on_assigned' ], 5 );
		add_action( 'ticketforge/ticket/commented', [ $this, 'on_commented' ], 5, 3 );
		add_action( 'ticketforge/ticket/deleted', [ $this, 'on_deleted' ] );
		add_action( 'deleted_post', [ $this, 'on_deleted_post' ] );
	}

	/**
	 * Reporter and assignee watch new tickets.
	 *
	 * @param Ticket $ticket Ticket.
	 */
	public function on_created( Ticket $ticket ): void {
		$this->watchers->watch( $ticket->id, $ticket->reporter_id );
		$this->watchers->watch( $ticket->id, (int) $ticket->assignee_id );
	}

	/**
	 * New assignees watch.
	 *
	 * @param Ticket $ticket Ticket.
	 */
	public function on_assigned( Ticket $ticket ): void {
		$this->watchers->watch( $ticket->id, (int) $ticket->assignee_id );
	}

	/**
	 * Commenters watch.
	 *
	 * @param Ticket      $ticket  Ticket.
	 * @param \WP_Comment $comment Comment.
	 * @param int         $user_id Author.
	 */
	public function on_commented( Ticket $ticket, \WP_Comment $comment, int $user_id ): void {
		$this->watchers->watch( $ticket->id, $user_id );
	}

	/**
	 * Clean up after deletion through the service.
	 *
	 * @param Ticket $ticket Ticket.
	 */
	public function on_deleted( Ticket $ticket ): void {
		$this->watchers->delete_for_ticket( $ticket->id );
	}

	/**
	 * Clean up after deletion from wp-admin.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_deleted_post( int $post_id ): void {
		$this->watchers->delete_for_ticket( $post_id );
	}

	/**
	 * Toggle watching; returns the new state.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $user_id   User.
	 */
	public function toggle( int $ticket_id, int $user_id ): bool {
		if ( $this->watchers->is_watching( $ticket_id, $user_id ) ) {
			$this->watchers->unwatch( $ticket_id, $user_id );
			return false;
		}
		$this->watchers->watch( $ticket_id, $user_id );
		return true;
	}

	/**
	 * Is the user watching?
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $user_id   User.
	 */
	public function is_watching( int $ticket_id, int $user_id ): bool {
		return $this->watchers->is_watching( $ticket_id, $user_id );
	}

	/**
	 * Watcher user IDs.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @return list<int>
	 */
	public function watchers( int $ticket_id ): array {
		return $this->watchers->watchers( $ticket_id );
	}
}
