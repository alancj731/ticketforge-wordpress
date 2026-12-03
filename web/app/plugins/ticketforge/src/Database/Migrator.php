<?php
/**
 * Schema migrator.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Database;

use Ticketforge\Contracts\Hookable;

/**
 * Brings the database schema up to date, one versioned migration at a time.
 *
 * Why not just use the activation hook? Because deploys replace code without
 * re-activating plugins. Instead we compare a stored version number with the code's
 * latest migration on every request (a cheap, autoloaded option) and run what's missing.
 * Deploys also call `wp ticketforge migrate` explicitly.
 */
final class Migrator implements Hookable {

	public const OPTION = 'ticketforge_db_version';
	private const LOCK  = 'ticketforge_migrate';

	/**
	 * Create the migrator.
	 *
	 * @param \wpdb           $db         Database connection.
	 * @param Tables          $tables     Table names.
	 * @param list<Migration> $migrations Every migration the code knows about.
	 */
	public function __construct(
		private readonly \wpdb $db,
		private readonly Tables $tables,
		private readonly array $migrations,
	) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'maybe_migrate' ], 1 );
	}

	/**
	 * Run pending migrations if the stored version is behind.
	 */
	public function maybe_migrate(): void {
		if ( $this->needs_migration() ) {
			$this->migrate();
		}
	}

	/**
	 * Version currently applied to the database.
	 */
	public function current_version(): int {
		return (int) get_option( self::OPTION, 0 );
	}

	/**
	 * Highest version the code provides.
	 */
	public function latest_version(): int {
		$versions = array_map( static fn ( Migration $m ): int => $m->version(), $this->migrations );
		return [] === $versions ? 0 : max( $versions );
	}

	/**
	 * Whether any migration still has to run.
	 */
	public function needs_migration(): bool {
		return $this->current_version() < $this->latest_version();
	}

	/**
	 * Apply every pending migration in order.
	 *
	 * A MySQL named lock (GET_LOCK) makes sure that when two requests arrive at the same
	 * moment after a deploy, only one of them migrates.
	 *
	 * @return list<Migration> The migrations that were applied.
	 */
	public function migrate(): array {
		$locked = $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 10)', self::LOCK ) );
		if ( '1' !== (string) $locked ) {
			return [];
		}

		try {
			$migrations = $this->migrations;
			usort( $migrations, static fn ( Migration $a, Migration $b ): int => $a->version() <=> $b->version() );

			$applied = [];
			foreach ( $migrations as $migration ) {
				// Re-read inside the lock: another process may have migrated meanwhile.
				wp_cache_delete( self::OPTION, 'options' );
				if ( $migration->version() <= $this->current_version() ) {
					continue;
				}
				$migration->up( $this->db, $this->tables );
				update_option( self::OPTION, $migration->version(), true );
				$applied[] = $migration;
			}

			if ( [] !== $applied ) {
				/**
				 * Fires after migrations ran.
				 *
				 * @param list<Migration> $applied The migrations that were applied.
				 */
				do_action( 'ticketforge/migrated', $applied );
			}

			return $applied;
		} finally {
			$this->db->query( (string) $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK ) );
		}
	}

	/**
	 * Drop every Ticketforge table and forget the schema version (uninstall and tests only).
	 */
	public function drop_all(): void {
		foreach ( $this->tables->all() as $table ) {
			$this->db->query( (string) $this->db->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema change by design.
		}
		delete_option( self::OPTION );
	}
}
