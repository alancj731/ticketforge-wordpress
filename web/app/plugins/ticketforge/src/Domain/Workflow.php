<?php
/**
 * Workflow rules.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

use Ticketforge\Domain\Exception\InvalidTransition;

/**
 * Decides which status changes are allowed, like a Jira workflow:
 *
 *     To Do ──▶ In Progress ──▶ In Review ──▶ Done
 *       ▲          │  ▲             │          │
 *       └──────────┘  └─────────────┘          │
 *       ▲                                      │
 *       └──────────────── reopen ──────────────┘
 *
 * The class is immutable: once created, its rules never change.
 */
final class Workflow {

	/**
	 * The default rules: status value => statuses it may move to.
	 */
	public const DEFAULT_TRANSITIONS = [
		'todo'        => [ 'in_progress' ],
		'in_progress' => [ 'todo', 'in_review' ],
		'in_review'   => [ 'in_progress', 'done' ],
		'done'        => [ 'todo' ],
	];

	/**
	 * Create a workflow.
	 *
	 * @param array<string, list<Status>> $transitions Status value => allowed target statuses.
	 */
	private function __construct( private readonly array $transitions ) {
	}

	/**
	 * Build a workflow from plain strings (e.g. after a filter or from settings).
	 * Unknown statuses are ignored rather than crashing the site.
	 *
	 * @param array<mixed> $map Status value => list of status values.
	 */
	public static function from_array( array $map ): self {
		$transitions = [];
		foreach ( $map as $from => $targets ) {
			$from_status = Status::tryFrom( (string) $from );
			if ( null === $from_status || ! is_array( $targets ) ) {
				continue;
			}
			$transitions[ $from_status->value ] = array_values(
				array_filter(
					array_map( static fn ( mixed $to ): ?Status => Status::tryFrom( (string) $to ), $targets ),
					static fn ( ?Status $to ): bool => null !== $to && $to !== $from_status
				)
			);
		}
		return new self( $transitions );
	}

	/**
	 * The default Ticketforge workflow.
	 */
	public static function default(): self {
		return self::from_array( self::DEFAULT_TRANSITIONS );
	}

	/**
	 * Statuses reachable from the given one.
	 *
	 * @param Status $from Current status.
	 * @return list<Status>
	 */
	public function allowed_from( Status $from ): array {
		return $this->transitions[ $from->value ] ?? [];
	}

	/**
	 * Whether a ticket may move from one status to another.
	 *
	 * @param Status $from Current status.
	 * @param Status $to   Requested status.
	 */
	public function can_transition( Status $from, Status $to ): bool {
		return in_array( $to, $this->allowed_from( $from ), true );
	}

	/**
	 * Guard clause: throw unless the transition is allowed.
	 *
	 * @param Status $from Current status.
	 * @param Status $to   Requested status.
	 * @throws InvalidTransition When the workflow forbids the move.
	 */
	public function assert_transition( Status $from, Status $to ): void {
		if ( ! $this->can_transition( $from, $to ) ) {
			throw new InvalidTransition( $from, $to );
		}
	}

	/**
	 * Export the rules as plain strings (for JavaScript on the board).
	 *
	 * @return array<string, list<string>>
	 */
	public function to_array(): array {
		$map = [];
		foreach ( $this->transitions as $from => $targets ) {
			$map[ $from ] = array_map( static fn ( Status $to ): string => $to->value, $targets );
		}
		return $map;
	}
}
