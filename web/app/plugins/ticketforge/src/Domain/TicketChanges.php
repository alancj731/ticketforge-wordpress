<?php
/**
 * Ticket update input.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

use Ticketforge\Domain\Exception\ValidationFailed;

/**
 * A validated partial update: only the fields that were sent.
 *
 * "Not sent" and "set to empty" are different things: omitting assignee_id keeps the
 * assignee, sending assignee_id = null unassigns. That's why we track which keys exist.
 */
final readonly class TicketChanges {

	public const FIELDS = [ 'title', 'description', 'type', 'priority', 'assignee_id', 'parent_id', 'points', 'due_date', 'labels' ];

	/**
	 * Create from already-validated values. Prefer from_array().
	 *
	 * @param array<string, mixed> $values Field => typed value.
	 */
	private function __construct( private array $values ) {
	}

	/**
	 * Validate raw input. Unknown keys are ignored; "status" must go through a transition.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @throws ValidationFailed With every invalid field.
	 */
	public static function from_array( array $input ): self {
		$fields = new TicketFields();
		$values = [];

		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$raw = $input[ $field ];

			$values[ $field ] = match ( $field ) {
				'title'       => $fields->title( $raw ),
				'description' => $fields->description( $raw ),
				'type'        => $fields->type( $raw ),
				'priority'    => $fields->priority( $raw ),
				'assignee_id' => $fields->optional_id( 'assignee_id', $raw ),
				'parent_id'   => $fields->optional_id( 'parent_id', $raw ),
				'points'      => $fields->points( $raw ),
				'due_date'    => $fields->due_date( $raw ),
				'labels'      => $fields->labels( $raw ),
			};
		}

		if ( [] !== $fields->errors() ) {
			throw new ValidationFailed( $fields->errors() );
		}

		return new self( $values );
	}

	/**
	 * Whether the field was sent.
	 *
	 * @param string $field Field name.
	 */
	public function has( string $field ): bool {
		return array_key_exists( $field, $this->values );
	}

	/**
	 * The new value of a field (check has() first).
	 *
	 * @param string $field Field name.
	 */
	public function get( string $field ): mixed {
		return $this->values[ $field ] ?? null;
	}

	/**
	 * Whether nothing was sent.
	 */
	public function is_empty(): bool {
		return [] === $this->values;
	}

	/**
	 * Names of the fields that were sent.
	 *
	 * @return list<string>
	 */
	public function fields(): array {
		return array_keys( $this->values );
	}
}
