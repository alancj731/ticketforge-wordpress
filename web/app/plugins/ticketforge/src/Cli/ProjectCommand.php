<?php
/**
 * `wp ticketforge project` command.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cli;

use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Project;
use Ticketforge\Domain\ProjectKey;
use Ticketforge\Repository\ProjectRepository;
use WP_CLI;

use function WP_CLI\Utils\format_items;

/**
 * Manage projects.
 */
final class ProjectCommand {

	/**
	 * Create the command.
	 *
	 * @param ProjectRepository $projects Project storage.
	 */
	public function __construct( private readonly ProjectRepository $projects ) {
	}

	/**
	 * List projects.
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
	 *   - ids
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );
		$format = $assoc_args['format'] ?? 'table';

		if ( 'ids' === $format ) {
			WP_CLI::log( implode( ' ', array_map( static fn ( Project $p ): int => $p->id, $this->projects->all() ) ) );
			return;
		}

		$rows = array_map(
			static fn ( Project $p ): array => [
				'id'      => $p->id,
				'key'     => $p->key,
				'name'    => $p->name,
				'lead'    => $p->lead_id > 0 ? ( get_userdata( $p->lead_id )->user_login ?? '' ) : '',
				'tickets' => $p->ticket_count,
			],
			$this->projects->all()
		);

		format_items( $format, $rows, [ 'id', 'key', 'name', 'lead', 'tickets' ] );
	}

	/**
	 * Create a project.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Project name.
	 *
	 * [--key=<key>]
	 * : Project key (2–10 uppercase letters/digits). Suggested from the name if omitted.
	 *
	 * [--description=<text>]
	 * : Description.
	 *
	 * [--lead=<user>]
	 * : Project lead (ID, login or email).
	 *
	 * [--porcelain]
	 * : Output only the new project's ID.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp ticketforge project create "Data Platform" --key=DATA --lead=admin
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function create( array $args, array $assoc_args ): void {
		$name = $args[0];
		$key  = $assoc_args['key'] ?? ProjectKey::suggest( $name );
		$lead = isset( $assoc_args['lead'] ) ? Users::resolve( $assoc_args['lead'] ) : 0;

		try {
			$project = $this->projects->create( $name, $key, $assoc_args['description'] ?? '', $lead );
		} catch ( ValidationFailed $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( isset( $assoc_args['porcelain'] ) ) {
			WP_CLI::log( (string) $project->id );
			return;
		}
		WP_CLI::success( sprintf( 'Created project %s (%s).', $project->name, $project->key ) );
	}
}
