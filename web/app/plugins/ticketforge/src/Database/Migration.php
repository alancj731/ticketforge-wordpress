<?php
/**
 * Migration contract.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Database;

/**
 * One versioned, forward-only schema change. Never edit a migration once it has shipped:
 * add a new one with a higher version instead.
 */
interface Migration {

	/**
	 * Monotonically increasing version number (1, 2, 3...).
	 */
	public function version(): int;

	/**
	 * Short description for logs and `wp ticketforge migrate`.
	 */
	public function description(): string;

	/**
	 * Apply the change.
	 *
	 * @param \wpdb  $db     Database connection.
	 * @param Tables $tables Table names.
	 */
	public function up( \wpdb $db, Tables $tables ): void;
}
