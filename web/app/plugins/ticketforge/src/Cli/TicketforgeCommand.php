<?php
/**
 * `wp ticketforge` command.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cli;

use Ticketforge\Database\Migrator;
use Ticketforge\Domain\Status;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use WP_CLI;

use function WP_CLI\Utils\format_items;
use function WP_CLI\Utils\get_flag_value;

/**
 * Manage Ticketforge: migrations, demo data and statistics.
 *
 * ## EXAMPLES
 *
 *     # Apply pending database migrations (run on every deploy)
 *     $ wp ticketforge migrate
 *
 *     # Fill a development site with demo projects, users and tickets
 *     $ wp ticketforge seed --tickets=60
 *
 *     # Ticket counts per project and status
 *     $ wp ticketforge stats
 */
final class TicketforgeCommand {

	/**
	 * Create the command.
	 *
	 * @param Migrator          $migrator Schema migrator.
	 * @param TicketRepository  $tickets  Ticket storage.
	 * @param ProjectRepository $projects Project storage.
	 * @param Seeder            $seeder   Demo data generator.
	 */
	public function __construct(
		private readonly Migrator $migrator,
		private readonly TicketRepository $tickets,
		private readonly ProjectRepository $projects,
		private readonly Seeder $seeder,
	) {
	}

	/**
	 * Apply pending database migrations.
	 *
	 * ## OPTIONS
	 *
	 * [--status]
	 * : Only show the current and latest schema versions.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp ticketforge migrate
	 *     Success: Applied 1 migration(s). Schema is at version 1.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function migrate( array $args, array $assoc_args ): void {
		unset( $args );

		if ( get_flag_value( $assoc_args, 'status', false ) ) {
			WP_CLI::log( sprintf( 'Current version: %d', $this->migrator->current_version() ) );
			WP_CLI::log( sprintf( 'Latest version:  %d', $this->migrator->latest_version() ) );
			return;
		}

		if ( ! $this->migrator->needs_migration() ) {
			WP_CLI::success( sprintf( 'Nothing to do. Schema is at version %d.', $this->migrator->current_version() ) );
			return;
		}

		$applied = $this->migrator->migrate();
		foreach ( $applied as $migration ) {
			WP_CLI::log( sprintf( '  ✔ %d: %s', $migration->version(), $migration->description() ) );
		}

		if ( [] === $applied ) {
			WP_CLI::error( 'Another process holds the migration lock. Try again in a moment.' );
		}

		WP_CLI::success( sprintf( 'Applied %d migration(s). Schema is at version %d.', count( $applied ), $this->migrator->current_version() ) );
	}

	/**
	 * Create demo users, projects and tickets.
	 *
	 * Refuses to run in production unless --force is given.
	 *
	 * ## OPTIONS
	 *
	 * [--tickets=<count>]
	 * : Tickets per project.
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--seed=<number>]
	 * : Random seed, so the same command always produces the same data.
	 * ---
	 * default: 42
	 * ---
	 *
	 * [--force]
	 * : Allow running in production.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp ticketforge seed --tickets=10
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function seed( array $args, array $assoc_args ): void {
		unset( $args );

		if ( 'production' === wp_get_environment_type() && ! get_flag_value( $assoc_args, 'force', false ) ) {
			WP_CLI::error( 'Refusing to create demo data in production. Use --force if you really mean it.' );
		}

		$per_project = max( 1, (int) ( $assoc_args['tickets'] ?? 25 ) );
		$seed        = (int) ( $assoc_args['seed'] ?? 42 );

		$result = $this->seeder->run( $per_project, $seed, static fn ( string $message ) => WP_CLI::log( $message ) );

		WP_CLI::success(
			sprintf( 'Created %d users, %d projects and %d tickets.', $result['users'], $result['projects'], $result['tickets'] )
		);
		WP_CLI::log( sprintf( 'Demo logins (password "%s"): %s', Seeder::PASSWORD, implode( ', ', array_keys( Seeder::USERS ) ) ) );
	}

	/**
	 * Show ticket counts per project and status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp ticketforge stats --format=json
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function stats( array $args, array $assoc_args ): void {
		unset( $args );

		$rows = [];
		foreach ( $this->projects->all() as $project ) {
			$counts = $this->tickets->count_by_status( $project->id );
			$rows[] = [ 'project' => $project->key ] + $counts + [ 'total' => array_sum( $counts ) ];
		}

		$columns = array_merge( [ 'project' ], array_map( static fn ( Status $s ): string => $s->value, Status::ordered() ), [ 'total' ] );
		format_items( $assoc_args['format'] ?? 'table', $rows, $columns );
	}
}
