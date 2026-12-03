<?php
/**
 * New-ticket input.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

use Ticketforge\Domain\Exception\ValidationFailed;

/**
 * Validated data for a ticket that doesn't exist yet.
 */
final readonly class TicketDraft {

	/**
	 * Create a draft. Prefer from_array(), which validates.
	 *
	 * @param int                     $project_id  Project term ID.
	 * @param string                  $title       Title.
	 * @param string                  $description Description.
	 * @param TicketType              $type        Type.
	 * @param Priority                $priority    Priority.
	 * @param int|null                $assignee_id Assignee.
	 * @param int|null                $parent_id   Parent epic.
	 * @param int|null                $points      Story points.
	 * @param \DateTimeImmutable|null $due_date    Due date.
	 * @param list<string>            $labels      Labels.
	 */
	public function __construct(
		public int $project_id,
		public string $title,
		public string $description = '',
		public TicketType $type = TicketType::Task,
		public Priority $priority = Priority::Medium,
		public ?int $assignee_id = null,
		public ?int $parent_id = null,
		public ?int $points = null,
		public ?\DateTimeImmutable $due_date = null,
		public array $labels = [],
	) {
	}

	/**
	 * Validate raw input.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @throws ValidationFailed With every invalid field.
	 */
	public static function from_array( array $input ): self {
		$fields = new TicketFields();

		$draft = new self(
			project_id: $fields->required_id( 'project_id', $input['project_id'] ?? null ),
			title: $fields->title( $input['title'] ?? '' ),
			description: $fields->description( $input['description'] ?? '' ),
			type: $fields->type( $input['type'] ?? TicketType::Task->value ),
			priority: $fields->priority( $input['priority'] ?? Priority::Medium->value ),
			assignee_id: $fields->optional_id( 'assignee_id', $input['assignee_id'] ?? null ),
			parent_id: $fields->optional_id( 'parent_id', $input['parent_id'] ?? null ),
			points: $fields->points( $input['points'] ?? null ),
			due_date: $fields->due_date( $input['due_date'] ?? null ),
			labels: $fields->labels( $input['labels'] ?? [] ),
		);

		if ( [] !== $fields->errors() ) {
			throw new ValidationFailed( $fields->errors() );
		}

		return $draft;
	}
}
