<?php
/**
 * Ticket number sequences.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Repository;

use Ticketforge\Database\Tables;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Atomic counter: must hit the database every time.

/**
 * Hands out ticket numbers per project: WEB-1, WEB-2, WEB-3...
 *
 * The naive approach, SELECT MAX(number)+1, breaks when two people create a ticket at the
 * same moment: both read 41, both write 42. Instead we use one atomic statement:
 *
 *     INSERT ... VALUES (project, LAST_INSERT_ID(1))
 *     ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)
 *
 * The row lock taken by the INSERT serialises concurrent callers, and LAST_INSERT_ID(expr)
 * stores the new value per connection, so each caller reads back its own number.
 */
final class SequenceRepository {

	/**
	 * Create the repository.
	 *
	 * @param \wpdb  $db     Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Tables $tables ) {
	}

	/**
	 * Reserve the next number for a project.
	 *
	 * @param int $project_id Project term ID.
	 * @throws \RuntimeException If the database refuses.
	 */
	public function next( int $project_id ): int {
		$ok = $this->db->query(
			(string) $this->db->prepare(
				'INSERT INTO %i (project_id, last_number) VALUES (%d, LAST_INSERT_ID(1))
				ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)',
				$this->tables->sequences,
				$project_id
			)
		);
		if ( false === $ok ) {
			throw new \RuntimeException( 'Could not reserve a ticket number: ' . $this->db->last_error );
		}
		return (int) $this->db->get_var( 'SELECT LAST_INSERT_ID()' );
	}

	/**
	 * The last number handed out for a project (0 if none).
	 *
	 * @param int $project_id Project term ID.
	 */
	public function current( int $project_id ): int {
		return (int) $this->db->get_var(
			$this->db->prepare( 'SELECT last_number FROM %i WHERE project_id = %d', $this->tables->sequences, $project_id )
		);
	}
}
