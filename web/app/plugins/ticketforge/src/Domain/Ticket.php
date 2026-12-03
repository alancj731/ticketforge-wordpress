<?php
/**
 * Ticket.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * An immutable snapshot of one ticket, assembled from wp_posts + wp_tf_tickets.
 *
 * To change a ticket, call TicketService; you get a fresh snapshot back.
 */
final readonly class Ticket {

	/**
	 * Create a snapshot.
	 *
	 * @param int                     $id          Post ID.
	 * @param TicketKey               $key         Human key, e.g. WEB-42.
	 * @param int                     $project_id  Project term ID.
	 * @param string                  $title       Summary.
	 * @param string                  $description Description (HTML).
	 * @param TicketType              $type        Type.
	 * @param Status                  $status      Status.
	 * @param Priority                $priority    Priority.
	 * @param int|null                $assignee_id Assignee user ID.
	 * @param int                     $reporter_id Reporter user ID.
	 * @param int|null                $parent_id   Parent epic post ID.
	 * @param int|null                $points      Story points.
	 * @param \DateTimeImmutable|null $due_date    Due date.
	 * @param \DateTimeImmutable      $created_at  Creation time (UTC).
	 * @param \DateTimeImmutable      $updated_at  Last change (UTC).
	 * @param list<string>            $labels      Label names.
	 */
	public function __construct(
		public int $id,
		public TicketKey $key,
		public int $project_id,
		public string $title,
		public string $description,
		public TicketType $type,
		public Status $status,
		public Priority $priority,
		public ?int $assignee_id,
		public int $reporter_id,
		public ?int $parent_id,
		public ?int $points,
		public ?\DateTimeImmutable $due_date,
		public \DateTimeImmutable $created_at,
		public \DateTimeImmutable $updated_at,
		public array $labels = [],
	) {
	}

	/**
	 * Whether the ticket is past its due date and still open.
	 *
	 * @param \DateTimeImmutable $today Today's date.
	 */
	public function is_overdue( \DateTimeImmutable $today ): bool {
		return null !== $this->due_date
			&& ! $this->status->is_closed()
			&& $this->due_date->format( 'Y-m-d' ) < $today->format( 'Y-m-d' );
	}
}
