<?php
/**
 * Ticket use cases.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Service;

use Ticketforge\Database\Transaction;
use Ticketforge\Domain\ActivityEntry;
use Ticketforge\Domain\Exception\ConcurrentModification;
use Ticketforge\Domain\Exception\NotFound;
use Ticketforge\Domain\Exception\TicketforgeException;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Project;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketChanges;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Domain\TicketKey;
use Ticketforge\Domain\TicketType;
use Ticketforge\Domain\Workflow;
use Ticketforge\PostType\LabelTaxonomy;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\ActivityRepository;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\SequenceRepository;
use Ticketforge\Repository\TicketRepository;

/**
 * The application service: every change to a ticket goes through here, whether it comes
 * from wp-admin, the REST API, a block or WP-CLI. One place to validate, log activity and
 * fire hooks means those entry points can never disagree.
 *
 * Hooks fire *after* the database transaction commits, so listeners (emails, webhooks)
 * never announce a change that was rolled back.
 */
final class TicketService {

	/**
	 * Create the service.
	 *
	 * @param TicketRepository   $tickets     Ticket storage.
	 * @param ProjectRepository  $projects    Project storage.
	 * @param SequenceRepository $sequences   Ticket numbers.
	 * @param ActivityRepository $activity    Audit log.
	 * @param Workflow           $workflow    Status rules.
	 * @param Transaction        $transaction Transaction helper.
	 */
	public function __construct(
		private readonly TicketRepository $tickets,
		private readonly ProjectRepository $projects,
		private readonly SequenceRepository $sequences,
		private readonly ActivityRepository $activity,
		private readonly Workflow $workflow,
		private readonly Transaction $transaction,
	) {
	}

	/**
	 * Get a ticket or throw.
	 *
	 * @param int $post_id Post ID.
	 * @throws NotFound When it doesn't exist.
	 */
	public function get( int $post_id ): Ticket {
		return $this->tickets->find( $post_id ) ?? throw NotFound::ticket( $post_id );
	}

	/**
	 * Get a ticket by key ("WEB-42") or throw.
	 *
	 * @param TicketKey $key Key.
	 * @throws NotFound When it doesn't exist.
	 */
	public function get_by_key( TicketKey $key ): Ticket {
		$project = $this->projects->find_by_key( $key->project_key ) ?? throw NotFound::ticket( (string) $key );
		return $this->tickets->find_by_number( $project->id, $key->number ) ?? throw NotFound::ticket( (string) $key );
	}

	/**
	 * Create a ticket.
	 *
	 * @param TicketDraft $draft    Validated input.
	 * @param int         $actor_id User creating it (becomes the reporter).
	 * @throws ValidationFailed When related records are invalid.
	 */
	public function create( TicketDraft $draft, int $actor_id ): Ticket {
		// Fail fast, before anything is written. attach() re-checks inside the transaction.
		if ( null === $this->projects->find( $draft->project_id ) ) {
			throw ValidationFailed::field( 'project_id', __( 'That project does not exist.', 'ticketforge' ) );
		}

		$post_id = $this->transaction->run(
			function () use ( $draft, $actor_id ): int {
				$post_id = wp_insert_post(
					[
						'post_type'      => TicketPostType::POST_TYPE,
						'post_status'    => 'publish',
						'post_title'     => sanitize_text_field( $draft->title ),
						'post_content'   => wp_kses_post( $draft->description ),
						'post_author'    => $actor_id,
						'comment_status' => 'open',
					],
					true
				);
				if ( is_wp_error( $post_id ) ) {
					throw new TicketforgeException( $post_id->get_error_message() );
				}

				$this->attach( $post_id, $draft, $actor_id );
				return $post_id;
			}
		);

		$ticket = $this->get( $post_id );

		/**
		 * Fires after a ticket has been created and committed.
		 *
		 * @param Ticket $ticket   The new ticket.
		 * @param int    $actor_id Who created it.
		 */
		do_action( 'ticketforge/ticket/created', $ticket, $actor_id );

		return $ticket;
	}

	/**
	 * Give an existing post its ticket row: number, project, fields and labels.
	 *
	 * Used by create() and by wp-admin, where WordPress creates the post itself.
	 *
	 * @param int         $post_id  Post ID of a tf_ticket post.
	 * @param TicketDraft $draft    Validated input.
	 * @param int         $actor_id Reporter.
	 * @throws ValidationFailed When related records are invalid.
	 */
	public function attach( int $post_id, TicketDraft $draft, int $actor_id ): void {
		$project = $this->projects->find( $draft->project_id )
			?? throw ValidationFailed::field( 'project_id', __( 'That project does not exist.', 'ticketforge' ) );
		$this->assert_assignee( $draft->assignee_id );
		$this->assert_parent( $draft->parent_id, $project, $draft->type, null );

		$this->transaction->run(
			function () use ( $post_id, $draft, $actor_id, $project ): void {
				$now = gmdate( 'Y-m-d H:i:s' );
				$this->tickets->insert(
					[
						'post_id'     => $post_id,
						'project_id'  => $project->id,
						'number'      => $this->sequences->next( $project->id ),
						'type'        => $draft->type->value,
						'status'      => Status::Todo->value,
						'priority'    => $draft->priority->weight(),
						'assignee_id' => $draft->assignee_id,
						'reporter_id' => $actor_id,
						'parent_id'   => $draft->parent_id,
						'points'      => $draft->points,
						'due_date'    => $draft->due_date?->format( 'Y-m-d' ),
						'created_at'  => $now,
						'updated_at'  => $now,
					]
				);

				wp_set_object_terms( $post_id, [ $project->id ], ProjectTaxonomy::TAXONOMY );
				wp_set_object_terms( $post_id, $draft->labels, LabelTaxonomy::TAXONOMY );

				$this->activity->log( $post_id, $actor_id, ActivityEntry::CREATED );
			}
		);
	}

	/**
	 * Update some fields of a ticket. Every changed field is written to the activity log.
	 *
	 * @param int           $post_id  Ticket post ID.
	 * @param TicketChanges $changes  Validated partial input.
	 * @param int           $actor_id User making the change.
	 * @return Ticket The updated ticket.
	 * @throws NotFound When the ticket doesn't exist. Also throws ValidationFailed for invalid related records.
	 */
	public function update( int $post_id, TicketChanges $changes, int $actor_id ): Ticket {
		$before = $this->get( $post_id );
		if ( $changes->is_empty() ) {
			return $before;
		}

		$project = $this->projects->find( $before->project_id ) ?? throw NotFound::project( $before->project_id );
		if ( $changes->has( 'assignee_id' ) ) {
			$this->assert_assignee( $this->int_or_null( $changes->get( 'assignee_id' ) ) );
		}
		if ( $changes->has( 'parent_id' ) || $changes->has( 'type' ) ) {
			$type   = $changes->has( 'type' ) ? $changes->get( 'type' ) : $before->type;
			$parent = $changes->has( 'parent_id' ) ? $this->int_or_null( $changes->get( 'parent_id' ) ) : $before->parent_id;
			$this->assert_parent( $parent, $project, $type instanceof TicketType ? $type : $before->type, $before->id );
		}

		$diff = $this->diff( $before, $changes );
		if ( [] === $diff ) {
			return $before;
		}

		$this->transaction->run(
			function () use ( $before, $changes, $diff, $actor_id ): void {
				$post_fields = [];
				if ( isset( $diff['title'] ) ) {
					$post_fields['post_title'] = sanitize_text_field( (string) $changes->get( 'title' ) );
				}
				if ( isset( $diff['description'] ) ) {
					$post_fields['post_content'] = wp_kses_post( (string) $changes->get( 'description' ) );
				}
				if ( [] !== $post_fields ) {
					$result = wp_update_post( [ 'ID' => $before->id ] + $post_fields, true );
					if ( is_wp_error( $result ) ) {
						throw new TicketforgeException( $result->get_error_message() );
					}
				}

				$row = [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
				foreach ( [ 'type', 'priority', 'assignee_id', 'parent_id', 'points', 'due_date' ] as $column ) {
					if ( array_key_exists( $column, $diff ) ) {
						$row[ $column ] = $this->column_value( $column, $changes->get( $column ) );
					}
				}
				$this->tickets->update( $before->id, $row );

				if ( isset( $diff['labels'] ) ) {
					wp_set_object_terms( $before->id, (array) $changes->get( 'labels' ), LabelTaxonomy::TAXONOMY );
				}

				foreach ( $diff as $field => [$old, $new] ) {
					$this->activity->log( $before->id, $actor_id, ActivityEntry::UPDATED, $field, $old, $new );
				}
			}
		);

		$after = $this->get( $post_id );

		/**
		 * Fires after a ticket's fields changed.
		 *
		 * @param Ticket                                       $after    Updated ticket.
		 * @param array<string, array{0: ?string, 1: ?string}> $diff     Field => [old, new].
		 * @param int                                          $actor_id Who changed it.
		 * @param Ticket                                       $before   Ticket before the change.
		 */
		do_action( 'ticketforge/ticket/updated', $after, $diff, $actor_id, $before );

		if ( array_key_exists( 'assignee_id', $diff ) && null !== $after->assignee_id ) {
			/**
			 * Fires when a ticket gets a (new) assignee.
			 *
			 * @param Ticket $after    The ticket.
			 * @param int    $actor_id Who assigned it.
			 */
			do_action( 'ticketforge/ticket/assigned', $after, $actor_id );
		}

		return $after;
	}

	/**
	 * Move a ticket to another status, following the workflow.
	 *
	 * @param int    $post_id  Ticket post ID.
	 * @param Status $to       Target status.
	 * @param int    $actor_id User moving it.
	 * @return Ticket The updated ticket.
	 * @throws \Ticketforge\Domain\Exception\InvalidTransition When the workflow forbids it.
	 * @throws ConcurrentModification When someone else moved it first.
	 */
	public function transition( int $post_id, Status $to, int $actor_id ): Ticket {
		$before = $this->get( $post_id );
		if ( $before->status === $to ) {
			// Already there: dragging a card onto its own column is a no-op.
			return $before;
		}

		$this->workflow->assert_transition( $before->status, $to );

		$this->transaction->run(
			function () use ( $before, $to, $actor_id ): void {
				if ( ! $this->tickets->compare_and_set_status( $before->id, $before->status, $to ) ) {
					throw new ConcurrentModification();
				}
				$this->activity->log( $before->id, $actor_id, ActivityEntry::TRANSITIONED, 'status', $before->status->value, $to->value );
			}
		);

		$after = $this->get( $post_id );

		/**
		 * Fires after a ticket changed status.
		 *
		 * @param Ticket $after    The ticket.
		 * @param Status $from     Previous status.
		 * @param Status $to       New status.
		 * @param int    $actor_id Who moved it.
		 */
		do_action( 'ticketforge/ticket/transitioned', $after, $before->status, $to, $actor_id );

		return $after;
	}

	/**
	 * Permanently delete a ticket. TicketLifecycle cleans up the custom tables.
	 *
	 * @param int $post_id Ticket post ID.
	 * @throws NotFound When it doesn't exist.
	 */
	public function delete( int $post_id ): void {
		$ticket = $this->get( $post_id );
		wp_delete_post( $ticket->id, true );

		/**
		 * Fires after a ticket was deleted.
		 *
		 * @param Ticket $ticket The deleted ticket (last snapshot).
		 */
		do_action( 'ticketforge/ticket/deleted', $ticket );
	}

	/**
	 * Workflow rules, e.g. for the board UI.
	 */
	public function workflow(): Workflow {
		return $this->workflow;
	}

	/**
	 * Compute which fields really change, as strings for the activity log.
	 *
	 * @param Ticket        $before  Current ticket.
	 * @param TicketChanges $changes Requested changes.
	 * @return array<string, array{0: ?string, 1: ?string}> Field => [old, new].
	 */
	private function diff( Ticket $before, TicketChanges $changes ): array {
		$current = [
			'title'       => $before->title,
			'description' => $before->description,
			'type'        => $before->type->value,
			'priority'    => $before->priority->value,
			'assignee_id' => null === $before->assignee_id ? null : (string) $before->assignee_id,
			'parent_id'   => null === $before->parent_id ? null : (string) $before->parent_id,
			'points'      => null === $before->points ? null : (string) $before->points,
			'due_date'    => $before->due_date?->format( 'Y-m-d' ),
			'labels'      => implode( ', ', $before->labels ),
		];

		$diff = [];
		foreach ( $changes->fields() as $field ) {
			$new = $this->as_string( $field, $changes->get( $field ) );
			$old = $current[ $field ];
			if ( 'description' === $field ) {
				$new = wp_kses_post( (string) $new );
			} elseif ( 'title' === $field ) {
				$new = sanitize_text_field( (string) $new );
			}
			if ( $old !== $new ) {
				$diff[ $field ] = [ $old, $new ];
			}
		}
		return $diff;
	}

	/**
	 * Normalise a typed value to the string stored in the activity log.
	 *
	 * @param string $field Field.
	 * @param mixed  $value Typed value.
	 */
	private function as_string( string $field, mixed $value ): ?string {
		return match ( true ) {
			null === $value                       => null,
			$value instanceof \BackedEnum         => (string) $value->value,
			$value instanceof \DateTimeInterface  => $value->format( 'Y-m-d' ),
			'labels' === $field && is_array( $value ) => implode( ', ', $this->sorted_strings( $value ) ),
			is_scalar( $value )                   => (string) $value,
			default                               => null,
		};
	}

	/**
	 * Sort a list of labels for stable comparisons.
	 *
	 * @param array<mixed> $values Values.
	 * @return list<string>
	 */
	private function sorted_strings( array $values ): array {
		$strings = array_map( static fn ( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', $values );
		sort( $strings );
		return $strings;
	}

	/**
	 * Convert a typed field value to its database column value.
	 *
	 * @param string $column Column.
	 * @param mixed  $value  Typed value.
	 */
	private function column_value( string $column, mixed $value ): int|string|null {
		return match ( true ) {
			null === $value                                          => null,
			'priority' === $column && $value instanceof \Ticketforge\Domain\Priority => $value->weight(),
			$value instanceof \BackedEnum                            => (string) $value->value,
			$value instanceof \DateTimeInterface                     => $value->format( 'Y-m-d' ),
			is_int( $value )                                         => $value,
			is_scalar( $value )                                      => (string) $value,
			default                                                  => null,
		};
	}

	/**
	 * Cast to int or null.
	 *
	 * @param mixed $value Value.
	 */
	private function int_or_null( mixed $value ): ?int {
		return is_int( $value ) ? $value : null;
	}

	/**
	 * The assignee, if any, must be an existing user.
	 *
	 * @param int|null $user_id User ID.
	 * @throws ValidationFailed When the user doesn't exist.
	 */
	private function assert_assignee( ?int $user_id ): void {
		if ( null !== $user_id && false === get_userdata( $user_id ) ) {
			throw ValidationFailed::field( 'assignee_id', __( 'The assignee does not exist.', 'ticketforge' ) );
		}
	}

	/**
	 * The parent, if any, must be an epic in the same project, and epics can't have parents.
	 *
	 * @param int|null   $parent_id Parent post ID.
	 * @param Project    $project   The ticket's project.
	 * @param TicketType $type      The ticket's type.
	 * @param int|null   $self_id   The ticket's own ID (when updating).
	 * @throws ValidationFailed When the parent is invalid.
	 */
	private function assert_parent( ?int $parent_id, Project $project, TicketType $type, ?int $self_id ): void {
		if ( null === $parent_id ) {
			return;
		}
		if ( TicketType::Epic === $type ) {
			throw ValidationFailed::field( 'parent_id', __( 'Epics cannot have a parent.', 'ticketforge' ) );
		}
		$parent = $this->tickets->find( $parent_id );
		if ( null === $parent || $parent->id === $self_id || ! $parent->type->can_have_children() || $parent->project_id !== $project->id ) {
			throw ValidationFailed::field( 'parent_id', __( 'The parent must be an epic in the same project.', 'ticketforge' ) );
		}
	}
}
