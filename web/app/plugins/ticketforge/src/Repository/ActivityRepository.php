<?php
/**
 * Activity log storage.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Repository;

use Ticketforge\Database\Tables;
use Ticketforge\Domain\ActivityEntry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; caching is handled by callers.

/**
 * Append-only audit log of ticket changes.
 */
final class ActivityRepository {

	/**
	 * Create the repository.
	 *
	 * @param \wpdb  $db     Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Tables $tables ) {
	}

	/**
	 * Record something that happened to a ticket.
	 *
	 * @param int         $ticket_id Ticket post ID.
	 * @param int         $user_id   Who did it (0 = system).
	 * @param string      $action    One of the ActivityEntry constants.
	 * @param string|null $field     Changed field.
	 * @param string|null $old_value Previous value.
	 * @param string|null $new_value New value.
	 */
	public function log( int $ticket_id, int $user_id, string $action, ?string $field = null, ?string $old_value = null, ?string $new_value = null ): int {
		$this->db->insert(
			$this->tables->activity,
			[
				'ticket_id'  => $ticket_id,
				'user_id'    => $user_id,
				'action'     => $action,
				'field'      => $field,
				'old_value'  => $old_value,
				'new_value'  => $new_value,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%d', '%d', '%s', '%s', '%s', '%s', '%s' ]
		);
		return (int) $this->db->insert_id;
	}

	/**
	 * Most recent entries for a ticket, newest first.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $limit     Maximum entries.
	 * @return list<ActivityEntry>
	 */
	public function for_ticket( int $ticket_id, int $limit = 50 ): array {
		/**
		 * Rows from the activity table.
		 *
		 * @var list<array<string, string|null>> $rows
		 */
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT * FROM %i WHERE ticket_id = %d ORDER BY created_at DESC, id DESC LIMIT %d',
				$this->tables->activity,
				$ticket_id,
				$limit
			),
			ARRAY_A
		);

		return array_map( [ $this, 'hydrate' ], $rows );
	}

	/**
	 * Delete entries older than a date. Returns how many were removed.
	 *
	 * @param \DateTimeImmutable $before Cut-off (UTC).
	 * @param int                $batch  Maximum rows per call, to keep each query short.
	 */
	public function prune( \DateTimeImmutable $before, int $batch = 5000 ): int {
		return (int) $this->db->query(
			(string) $this->db->prepare(
				'DELETE FROM %i WHERE created_at < %s LIMIT %d',
				$this->tables->activity,
				$before->format( 'Y-m-d H:i:s' ),
				$batch
			)
		);
	}

	/**
	 * Remove a ticket's history (when the ticket is deleted).
	 *
	 * @param int $ticket_id Ticket post ID.
	 */
	public function delete_for_ticket( int $ticket_id ): void {
		$this->db->delete( $this->tables->activity, [ 'ticket_id' => $ticket_id ], [ '%d' ] );
	}

	/**
	 * Turn a row into an entry.
	 *
	 * @param array<string, string|null> $row Database row.
	 */
	private function hydrate( array $row ): ActivityEntry {
		return new ActivityEntry(
			id: (int) $row['id'],
			ticket_id: (int) $row['ticket_id'],
			user_id: (int) $row['user_id'],
			action: (string) $row['action'],
			field: $row['field'],
			old_value: $row['old_value'],
			new_value: $row['new_value'],
			created_at: new \DateTimeImmutable( (string) $row['created_at'], new \DateTimeZone( 'UTC' ) ),
		);
	}
}
