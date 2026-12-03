<?php
/**
 * Watcher storage.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Repository;

use Ticketforge\Database\Tables;

/**
 * Who watches which ticket.
 */
final class WatcherRepository {

	/**
	 * Create the repository.
	 *
	 * @param \wpdb  $db     Database.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Tables $tables ) {
	}

	/**
	 * Start watching (no-op if already watching).
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $user_id   User.
	 */
	public function watch( int $ticket_id, int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		// INSERT IGNORE: the primary key (ticket_id, user_id) silently rejects duplicates.
		$this->db->query(
			(string) $this->db->prepare(
				'INSERT IGNORE INTO %i (ticket_id, user_id, created_at) VALUES (%d, %d, %s)',
				$this->tables->watchers,
				$ticket_id,
				$user_id,
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * Stop watching.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $user_id   User.
	 */
	public function unwatch( int $ticket_id, int $user_id ): void {
		$this->db->delete(
			$this->tables->watchers,
			[
				'ticket_id' => $ticket_id,
				'user_id'   => $user_id,
			],
			[ '%d', '%d' ]
		);
	}

	/**
	 * Is the user watching the ticket?
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $user_id   User.
	 */
	public function is_watching( int $ticket_id, int $user_id ): bool {
		return null !== $this->db->get_var(
			(string) $this->db->prepare( 'SELECT 1 FROM %i WHERE ticket_id = %d AND user_id = %d', $this->tables->watchers, $ticket_id, $user_id )
		);
	}

	/**
	 * User IDs watching a ticket.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @return list<int>
	 */
	public function watchers( int $ticket_id ): array {
		$ids = $this->db->get_col(
			(string) $this->db->prepare( 'SELECT user_id FROM %i WHERE ticket_id = %d ORDER BY created_at', $this->tables->watchers, $ticket_id )
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Forget all watchers of a deleted ticket.
	 *
	 * @param int $ticket_id Ticket post ID.
	 */
	public function delete_for_ticket( int $ticket_id ): void {
		$this->db->delete( $this->tables->watchers, [ 'ticket_id' => $ticket_id ], [ '%d' ] );
	}
}
