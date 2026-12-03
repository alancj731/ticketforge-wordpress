<?php
/**
 * Domain events → background jobs.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Settings\Settings;

/**
 * Listens to Ticketforge's own action hooks and queues the slow follow-up work
 * (emails, webhooks) as background jobs.
 *
 * Payloads are small, JSON-safe arrays (IDs and event details, never objects): the queue
 * stores them in the database, and handlers reload fresh data when they run.
 */
final class EventRelay implements Hookable {

	/**
	 * Create the relay.
	 *
	 * @param Queue $queue Job queue.
	 */
	public function __construct( private readonly Queue $queue ) {
	}

	/**
	 * Attach hooks (priority 20: after auto-watching at 5).
	 */
	public function register_hooks(): void {
		add_action( 'ticketforge/ticket/created', [ $this, 'created' ], 20, 2 );
		add_action( 'ticketforge/ticket/updated', [ $this, 'updated' ], 20, 3 );
		add_action( 'ticketforge/ticket/assigned', [ $this, 'assigned' ], 20, 2 );
		add_action( 'ticketforge/ticket/transitioned', [ $this, 'transitioned' ], 20, 4 );
		add_action( 'ticketforge/ticket/commented', [ $this, 'commented' ], 20, 3 );
		add_action( 'ticketforge/ticket/deleted', [ $this, 'deleted' ], 20 );
	}

	/**
	 * A ticket was created.
	 *
	 * @param Ticket $ticket   Ticket.
	 * @param int    $actor_id Actor.
	 */
	public function created( Ticket $ticket, int $actor_id ): void {
		$this->dispatch( 'ticket.created', $ticket, $actor_id );
	}

	/**
	 * Fields changed.
	 *
	 * @param Ticket                                       $ticket   Ticket.
	 * @param array<string, array{0: ?string, 1: ?string}> $diff     Changes.
	 * @param int                                          $actor_id Actor.
	 */
	public function updated( Ticket $ticket, array $diff, int $actor_id ): void {
		$this->dispatch( 'ticket.updated', $ticket, $actor_id, [ 'fields' => array_keys( $diff ) ] );
	}

	/**
	 * Assignee changed.
	 *
	 * @param Ticket $ticket   Ticket.
	 * @param int    $actor_id Actor.
	 */
	public function assigned( Ticket $ticket, int $actor_id ): void {
		$this->dispatch( 'ticket.assigned', $ticket, $actor_id, [ 'assignee_id' => $ticket->assignee_id ] );
	}

	/**
	 * Status changed.
	 *
	 * @param Ticket $ticket   Ticket.
	 * @param Status $from     Old status.
	 * @param Status $to       New status.
	 * @param int    $actor_id Actor.
	 */
	public function transitioned( Ticket $ticket, Status $from, Status $to, int $actor_id ): void {
		$this->dispatch(
			'ticket.transitioned',
			$ticket,
			$actor_id,
			[
				'from' => $from->value,
				'to'   => $to->value,
			]
		);
	}

	/**
	 * New comment.
	 *
	 * @param Ticket      $ticket   Ticket.
	 * @param \WP_Comment $comment  Comment.
	 * @param int         $actor_id Author.
	 */
	public function commented( Ticket $ticket, \WP_Comment $comment, int $actor_id ): void {
		$this->dispatch( 'ticket.commented', $ticket, $actor_id, [ 'comment_id' => (int) $comment->comment_ID ] );
	}

	/**
	 * Ticket deleted: keep a snapshot, the ticket will be gone when the job runs.
	 *
	 * @param Ticket $ticket Ticket.
	 */
	public function deleted( Ticket $ticket ): void {
		$this->dispatch( 'ticket.deleted', $ticket, get_current_user_id(), [ 'title' => $ticket->title ] );
	}

	/**
	 * Queue the jobs this event needs.
	 *
	 * @param string               $event    Event name.
	 * @param Ticket               $ticket   Ticket.
	 * @param int                  $actor_id Actor.
	 * @param array<string, mixed> $data     Event details.
	 */
	private function dispatch( string $event, Ticket $ticket, int $actor_id, array $data = [] ): void {
		$payload  = new EventPayload( $event, $ticket->id, (string) $ticket->key, $actor_id, $data, gmdate( DATE_ATOM ) );
		$settings = Settings::load();

		if ( $settings->notifications_enabled && in_array( $event, SendNotifications::EVENTS, true ) ) {
			$this->queue->enqueue( SendNotifications::HOOK, $payload->to_array() );
		}
		if ( $settings->webhooks_enabled() ) {
			// Each delivery gets an ID so receivers can ignore duplicates (retries resend it).
			$delivery = new EventPayload( $event, $ticket->id, (string) $ticket->key, $actor_id, $data, $payload->occurred_at, wp_generate_uuid4() );
			$this->queue->enqueue( DeliverWebhook::HOOK, $delivery->to_array() );
		}
	}
}
