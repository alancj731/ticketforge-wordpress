<?php
/**
 * Notification emails.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Service\UserDirectory;
use Ticketforge\Service\WatchService;

/**
 * Background job: email the people who care about a ticket event.
 *
 * Recipients by event:
 *   created, assigned        → the assignee
 *   transitioned, commented  → watchers and the assignee
 *
 * Never the person who did it, and only people who can still see tickets.
 */
final class SendNotifications {

	public const HOOK   = 'ticketforge/job/notify';
	public const EVENTS = [ 'ticket.created', 'ticket.assigned', 'ticket.transitioned', 'ticket.commented' ];

	/**
	 * Create the job.
	 *
	 * @param TicketRepository $tickets  Tickets.
	 * @param WatchService     $watchers Watchers.
	 * @param UserDirectory    $users    Names.
	 * @param Mailer           $mailer   Email.
	 */
	public function __construct(
		private readonly TicketRepository $tickets,
		private readonly WatchService $watchers,
		private readonly UserDirectory $users,
		private readonly Mailer $mailer,
	) {
	}

	/**
	 * Run the job.
	 *
	 * @param EventPayload $payload Event.
	 * @return int Emails sent.
	 */
	public function handle( EventPayload $payload ): int {
		$ticket = $this->tickets->find( $payload->ticket_id );
		if ( null === $ticket ) {
			return 0;
			// Deleted in the meantime: nothing to say.
		}

		[ $subject, $heading, $paragraphs ] = $this->message( $payload, $ticket );

		$sent = 0;
		foreach ( $this->recipients( $payload->event, $ticket, $payload->actor_id ) as $user ) {
			$sent += (int) $this->mailer->send(
				$user->user_email,
				$subject,
				$heading,
				$paragraphs,
				(string) get_permalink( $ticket->id ),
				__( 'Open ticket', 'ticketforge' )
			);
		}
		return $sent;
	}

	/**
	 * Who gets an email.
	 *
	 * @param string $event    Event.
	 * @param Ticket $ticket   Ticket.
	 * @param int    $actor_id Actor (never notified).
	 * @return list<\WP_User>
	 */
	private function recipients( string $event, Ticket $ticket, int $actor_id ): array {
		$ids = [ (int) $ticket->assignee_id ];
		if ( in_array( $event, [ 'ticket.transitioned', 'ticket.commented' ], true ) ) {
			$ids = array_merge( $ids, $this->watchers->watchers( $ticket->id ) );
		}

		$users = [];
		foreach ( array_unique( $ids ) as $id ) {
			$user = $id > 0 && $id !== $actor_id ? get_userdata( $id ) : false;
			if ( false !== $user && user_can( $user, Capabilities::VIEW ) ) {
				$users[] = $user;
			}
		}
		return $users;
	}

	/**
	 * Subject, heading and body for an event.
	 *
	 * @param EventPayload $payload Event.
	 * @param Ticket       $ticket  Ticket.
	 * @return array{0: string, 1: string, 2: list<string>}
	 */
	private function message( EventPayload $payload, Ticket $ticket ): array {
		$actor = $this->users->name( $payload->actor_id );
		$key   = (string) $ticket->key;
		$title = esc_html( $ticket->title );

		switch ( $payload->event ) {
			case 'ticket.transitioned':
				$to = Status::tryFrom( $payload->string( 'to' ) );
				$to = null === $to ? '' : $to->label();
				return [
					/* translators: 1: ticket key, 2: status, 3: person. */
					sprintf( __( '[%1$s] Moved to %2$s by %3$s', 'ticketforge' ), $key, $to, $actor ),
					/* translators: %s: status. */
					sprintf( __( 'Moved to %s', 'ticketforge' ), $to ),
					[
						/* translators: 1: person, 2: ticket key, 3: ticket title, 4: status. */
						sprintf( __( '%1$s moved <strong>%2$s %3$s</strong> to %4$s.', 'ticketforge' ), esc_html( $actor ), esc_html( $key ), $title, esc_html( $to ) ),
					],
				];

			case 'ticket.commented':
				$comment = get_comment( $payload->int( 'comment_id' ) );
				$excerpt = $comment instanceof \WP_Comment ? wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 60 ) : '';
				return [
					/* translators: 1: ticket key, 2: person. */
					sprintf( __( '[%1$s] New comment from %2$s', 'ticketforge' ), $key, $actor ),
					/* translators: %s: person. */
					sprintf( __( '%s commented', 'ticketforge' ), $actor ),
					[
						/* translators: 1: ticket key, 2: ticket title. */
						sprintf( __( 'On <strong>%1$s %2$s</strong>:', 'ticketforge' ), esc_html( $key ), $title ),
						'<em>' . esc_html( $excerpt ) . '</em>',
					],
				];

			default:
				// ticket.created, ticket.assigned.
				return [
					/* translators: 1: ticket key, 2: ticket title. */
					sprintf( __( '[%1$s] Assigned to you: %2$s', 'ticketforge' ), $key, $ticket->title ),
					__( 'A ticket was assigned to you', 'ticketforge' ),
					[
						/* translators: 1: person, 2: ticket key, 3: ticket title. */
						sprintf( __( '%1$s assigned <strong>%2$s %3$s</strong> to you.', 'ticketforge' ), esc_html( $actor ), esc_html( $key ), $title ),
						/* translators: 1: priority, 2: type. */
						sprintf( __( 'Priority: %1$s · Type: %2$s', 'ticketforge' ), esc_html( $ticket->priority->label() ), esc_html( $ticket->type->label() ) ),
					],
				];
		}
	}
}
