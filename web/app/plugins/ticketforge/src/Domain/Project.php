<?php
/**
 * Project.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * A project (a `tf_project` term), read-only.
 */
final readonly class Project {

	/**
	 * Create a project snapshot.
	 *
	 * @param int    $id           Term ID.
	 * @param string $name         Display name.
	 * @param string $slug         URL slug (lowercase key).
	 * @param string $key          Project key, e.g. "WEB".
	 * @param string $description  Description.
	 * @param int    $lead_id      Project lead user ID (0 = none).
	 * @param int    $ticket_count Number of tickets.
	 */
	public function __construct(
		public int $id,
		public string $name,
		public string $slug,
		public string $key,
		public string $description = '',
		public int $lead_id = 0,
		public int $ticket_count = 0,
	) {
	}
}
