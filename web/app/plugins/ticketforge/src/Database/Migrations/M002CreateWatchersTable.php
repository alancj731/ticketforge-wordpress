<?php
/**
 * Migration 2: watchers.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Database\Migrations;

use Ticketforge\Database\Migration;
use Ticketforge\Database\Tables;

/**
 * Adds tf_watchers: who gets notified about a ticket.
 *
 * A new feature that needs a schema change ships as a new migration. Never edit a
 * migration that has already run somewhere: its version is recorded, so the edit would
 * silently never apply.
 */
final class M002CreateWatchersTable implements Migration {

	/**
	 * Schema version this migration brings the database to.
	 */
	public function version(): int {
		return 2;
	}

	/**
	 * Human-readable summary (shown by `wp ticketforge migrate --status`).
	 */
	public function description(): string {
		return 'Create tf_watchers table';
	}

	/**
	 * Apply the migration.
	 *
	 * @param \wpdb  $db     Database.
	 * @param Tables $tables Table names.
	 */
	public function up( \wpdb $db, Tables $tables ): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// The composite primary key makes "watch" idempotent and "who watches X" fast;
		// the user_id index serves "what do I watch".
		dbDelta(
			"CREATE TABLE {$tables->watchers} (
				ticket_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (ticket_id,user_id),
				KEY user_id (user_id)
			) {$db->get_charset_collate()};"
		);
	}
}
