<?php
/**
 * Migrator integration tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Database\Migrator;

final class MigratorTest extends TestCase {

	public function test_schema_is_up_to_date_after_bootstrap(): void {
		$migrator = $this->plugin()->migrator();

		$this->assertFalse( $migrator->needs_migration() );
		$this->assertSame( $migrator->latest_version(), (int) get_option( Migrator::OPTION ) );
	}

	public function test_every_custom_table_exists(): void {
		global $wpdb;

		foreach ( $this->plugin()->tables()->all() as $table ) {
			if ( str_ends_with( $table, 'tf_watchers' ) && $this->plugin()->migrator()->latest_version() < 2 ) {
				continue; // Added by a later migration.
			}
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->assertSame( $table, $found, "Missing table {$table}" );
		}
	}

	public function test_running_again_is_a_no_op(): void {
		$this->assertSame( [], $this->plugin()->migrator()->migrate() );
	}
}
