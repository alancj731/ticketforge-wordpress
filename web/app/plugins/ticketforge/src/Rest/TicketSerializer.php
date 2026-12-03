<?php
/**
 * Ticket → JSON.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Domain\ActivityEntry;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\Workflow;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Service\UserDirectory;
use Ticketforge\Service\WatchService;
use WP_Comment;

/**
 * Turns domain objects into the arrays the API returns. Used by the REST controllers and
 * by blocks that need the same data server-side, so both always agree.
 */
final class TicketSerializer {

	/**
	 * Create the serializer.
	 *
	 * @param UserDirectory     $users    User names.
	 * @param ProjectRepository $projects Projects.
	 * @param TicketRepository  $tickets  Tickets (for parent keys).
	 * @param Workflow          $workflow Workflow rules.
	 * @param WatchService      $watching Watchers.
	 */
	public function __construct(
		private readonly UserDirectory $users,
		private readonly ProjectRepository $projects,
		private readonly TicketRepository $tickets,
		private readonly Workflow $workflow,
		private readonly WatchService $watching,
	) {
	}

	/**
	 * Serialize a ticket.
	 *
	 * @param Ticket $ticket Ticket.
	 * @return array<string, mixed>
	 */
	public function ticket( Ticket $ticket ): array {
		$project = $this->projects->find( $ticket->project_id );
		$parent  = null === $ticket->parent_id ? null : $this->tickets->find( $ticket->parent_id );

		$can_transition = current_user_can( Capabilities::TRANSITION, $ticket->id );

		return [
			'id'                  => $ticket->id,
			'key'                 => (string) $ticket->key,
			'title'               => $ticket->title,
			'description'         => $ticket->description,
			'type'                => $ticket->type->value,
			'status'              => $ticket->status->value,
			'priority'            => $ticket->priority->value,
			'project'             => null === $project ? null : [
				'id'   => $project->id,
				'key'  => $project->key,
				'name' => $project->name,
			],
			'assignee'            => $this->user( $ticket->assignee_id ),
			'reporter'            => $this->user( $ticket->reporter_id ),
			'parent'              => null === $parent ? null : (string) $parent->key,
			'points'              => $ticket->points,
			'due_date'            => $ticket->due_date?->format( 'Y-m-d' ),
			'labels'              => $ticket->labels,
			'created_at'          => $ticket->created_at->format( DATE_ATOM ),
			'updated_at'          => $ticket->updated_at->format( DATE_ATOM ),
			'url'                 => get_permalink( $ticket->id ),
			'allowed_transitions' => $can_transition
				? array_map( static fn ( Status $s ): string => $s->value, $this->workflow->allowed_from( $ticket->status ) )
				: [],
			'watching'            => $this->watching->is_watching( $ticket->id, get_current_user_id() ),
			'can'                 => [
				'edit'       => current_user_can( 'edit_post', $ticket->id ),
				'transition' => $can_transition,
				'assign'     => current_user_can( Capabilities::ASSIGN, $ticket->id ),
				'delete'     => current_user_can( 'delete_post', $ticket->id ),
			],
		];
	}

	/**
	 * Permission-free summary of a ticket, for webhooks and other machine consumers that
	 * don't act as a logged-in user.
	 *
	 * @param Ticket $ticket Ticket.
	 * @return array<string, mixed>
	 */
	public function summary( Ticket $ticket ): array {
		return [
			'id'         => $ticket->id,
			'key'        => (string) $ticket->key,
			'title'      => $ticket->title,
			'type'       => $ticket->type->value,
			'status'     => $ticket->status->value,
			'priority'   => $ticket->priority->value,
			'assignee'   => $this->user( $ticket->assignee_id ),
			'reporter'   => $this->user( $ticket->reporter_id ),
			'labels'     => $ticket->labels,
			'due_date'   => $ticket->due_date?->format( 'Y-m-d' ),
			'url'        => get_permalink( $ticket->id ),
			'updated_at' => $ticket->updated_at->format( DATE_ATOM ),
		];
	}

	/**
	 * Serialize an activity entry with a human-readable summary.
	 *
	 * @param ActivityEntry $entry Entry.
	 * @return array<string, mixed>
	 */
	public function activity( ActivityEntry $entry ): array {
		return [
			'id'         => $entry->id,
			'action'     => $entry->action,
			'field'      => $entry->field,
			'old_value'  => $entry->old_value,
			'new_value'  => $entry->new_value,
			'user'       => $this->user( $entry->user_id ),
			'summary'    => ActivityFormatter::summary( $entry, $this->users ),
			'created_at' => $entry->created_at->format( DATE_ATOM ),
		];
	}

	/**
	 * Serialize a comment.
	 *
	 * @param WP_Comment $comment Comment.
	 * @return array<string, mixed>
	 */
	public function comment( WP_Comment $comment ): array {
		return [
			'id'         => (int) $comment->comment_ID,
			'author'     => $this->user( (int) $comment->user_id ),
			'content'    => wpautop( $comment->comment_content ),
			'created_at' => gmdate( DATE_ATOM, (int) strtotime( $comment->comment_date_gmt . ' UTC' ) ),
		];
	}

	/**
	 * A user reference.
	 *
	 * @param int|null $user_id User ID.
	 * @return array{id: int, name: string}|null
	 */
	public function user( ?int $user_id ): ?array {
		if ( null === $user_id || $user_id <= 0 ) {
			return null;
		}
		return [
			'id'   => $user_id,
			'name' => $this->users->name( $user_id ),
		];
	}
}
