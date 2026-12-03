<?php
/**
 * Migration 1: ticket tables.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Database\Migrations;

use Ticketforge\Database\Migration;
use Ticketforge\Database\Tables;

/**
 * Creates the tickets, sequences and activity tables.
 *
 * WordPress's dbDelta() compares this SQL with the live table and only applies the
 * differences. It is picky about formatting: one column per line, two spaces after PRIMARY KEY,
 * and KEY (not INDEX) for secondary indexes.
 */
final class M001CreateTicketTables implements Migration {

	/**
	 * Version number.
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return 'Create tf_tickets, tf_sequences and tf_activity tables';
	}

	/**
	 * Apply the migration.
	 *
	 * @param \wpdb  $db     Database connection.
	 * @param Tables $tables Table names.
	 */
	public function up( \wpdb $db, Tables $tables ): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $db->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$tables->tickets} (
				post_id bigint(20) unsigned NOT NULL,
				project_id bigint(20) unsigned NOT NULL,
				number int(10) unsigned NOT NULL,
				type varchar(20) NOT NULL DEFAULT 'task',
				status varchar(20) NOT NULL DEFAULT 'todo',
				priority tinyint(3) unsigned NOT NULL DEFAULT 3,
				assignee_id bigint(20) unsigned DEFAULT NULL,
				reporter_id bigint(20) unsigned NOT NULL DEFAULT 0,
				parent_id bigint(20) unsigned DEFAULT NULL,
				points smallint(5) unsigned DEFAULT NULL,
				due_date date DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (post_id),
				UNIQUE KEY project_number (project_id,number),
				KEY project_status (project_id,status,priority),
				KEY assignee_status (assignee_id,status),
				KEY parent_id (parent_id),
				KEY due_date (due_date)
			) {$collate};"
		);

		dbDelta(
			"CREATE TABLE {$tables->sequences} (
				project_id bigint(20) unsigned NOT NULL,
				last_number int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (project_id)
			) {$collate};"
		);

		dbDelta(
			"CREATE TABLE {$tables->activity} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				ticket_id bigint(20) unsigned NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				action varchar(32) NOT NULL,
				field varchar(32) DEFAULT NULL,
				old_value text DEFAULT NULL,
				new_value text DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY ticket_created (ticket_id,created_at),
				KEY created_at (created_at)
			) {$collate};"
		);
	}
}
