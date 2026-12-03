<?php
/**
 * Activity entry.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * One line of a ticket's history: "Ada changed status from To Do to In Progress".
 */
final readonly class ActivityEntry {

	public const CREATED      = 'created';
	public const UPDATED      = 'updated';
	public const TRANSITIONED = 'transitioned';
	public const COMMENTED    = 'commented';

	/**
	 * Create an entry.
	 *
	 * @param int                $id         Row ID.
	 * @param int                $ticket_id  Ticket post ID.
	 * @param int                $user_id    Who did it (0 = system).
	 * @param string             $action     One of the constants above.
	 * @param string|null        $field      Changed field, if any.
	 * @param string|null        $old_value  Previous value (raw).
	 * @param string|null        $new_value  New value (raw).
	 * @param \DateTimeImmutable $created_at When (UTC).
	 */
	public function __construct(
		public int $id,
		public int $ticket_id,
		public int $user_id,
		public string $action,
		public ?string $field,
		public ?string $old_value,
		public ?string $new_value,
		public \DateTimeImmutable $created_at,
	) {
	}
}
