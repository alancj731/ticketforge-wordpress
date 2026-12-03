<?php
/**
 * `wp ticketforge ticket` command.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cli;

use Ticketforge\Domain\Exception\TicketforgeException;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Domain\TicketKey;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Service\TicketService;
use WP_CLI;

use function WP_CLI\Utils\format_items;
use function WP_CLI\Utils\get_flag_value;

/**
 * List, inspect, create and move tickets.
 *
 * ## EXAMPLES
 *
 *     $ wp ticketforge ticket list --project=WEB --status=in_progress
 *     $ wp ticketforge ticket create --project=WEB --title="Fix login" --type=bug --assignee=sam
 *     $ wp ticketforge ticket transition WEB-12 in_review
 */
final class TicketCommand {

	private const FIELDS = [ 'key', 'title', 'type', 'status', 'priority', 'assignee', 'points', 'due_date' ];

	/**
	 * Create the command.
	 *
	 * @param TicketService     $service  Ticket use cases.
	 * @param TicketRepository  $tickets  Ticket storage.
	 * @param ProjectRepository $projects Project storage.
	 */
	public function __construct(
		private readonly TicketService $service,
		private readonly TicketRepository $tickets,
		private readonly ProjectRepository $projects,
	) {
	}

	/**
	 * List tickets.
	 *
	 * ## OPTIONS
	 *
	 * [--project=<key>]
	 * : Only this project.
	 *
	 * [--status=<status>]
	 * : Comma-separated statuses: todo, in_progress, in_review, done.
	 *
	 * [--assignee=<user>]
	 * : Assigned to this user (ID, login or email).
	 *
	 * [--search=<text>]
	 * : Text search, or an exact key.
	 *
	 * [--per-page=<n>]
	 * : Maximum tickets to show.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to show.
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
	 *   - count
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		unset( $args );

		$project_id = null;
		if ( isset( $assoc_args['project'] ) ) {
			$project    = $this->projects->find_by_key( $assoc_args['project'] ) ?? WP_CLI::error( 'Unknown project.' );
			$project_id = $project->id;
		}

		$statuses = [];
		foreach ( array_filter( explode( ',', $assoc_args['status'] ?? '' ) ) as $value ) {
			$statuses[] = Status::tryFrom( trim( $value ) ) ?? WP_CLI::error( sprintf( 'Unknown status "%s".', $value ) );
		}

		$page = $this->tickets->query(
			new TicketQuery(
				project_id: $project_id,
				statuses: $statuses,
				assignee_id: isset( $assoc_args['assignee'] ) ? Users::resolve( $assoc_args['assignee'] ) : null,
				search: $assoc_args['search'] ?? '',
				per_page: (int) ( $assoc_args['per-page'] ?? 50 ),
			)
		);

		$fields = isset( $assoc_args['fields'] ) ? explode( ',', $assoc_args['fields'] ) : self::FIELDS;
		format_items( $assoc_args['format'] ?? 'table', array_map( [ $this, 'row' ], $page->items ), $fields );
	}

	/**
	 * Show one ticket.
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Ticket key, e.g. WEB-12.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void {
		$ticket = $this->find( $args[0] );
		$row    = $this->row( $ticket ) + [
			'labels'      => implode( ', ', $ticket->labels ),
			'reporter'    => get_userdata( $ticket->reporter_id )->user_login ?? '',
			'created_at'  => $ticket->created_at->format( 'Y-m-d H:i' ),
			'description' => wp_strip_all_tags( $ticket->description ),
		];

		if ( 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			$pairs = [];
			foreach ( $row as $field => $value ) {
				$pairs[] = [
					'field' => $field,
					'value' => $value,
				];
			}
			format_items( 'table', $pairs, [ 'field', 'value' ] );
			return;
		}
		WP_CLI::print_value( $row, [ 'format' => $assoc_args['format'] ] );
	}

	/**
	 * Create a ticket.
	 *
	 * ## OPTIONS
	 *
	 * --project=<key>
	 * : Project key.
	 *
	 * --title=<title>
	 * : Title.
	 *
	 * [--description=<text>]
	 * : Description.
	 *
	 * [--type=<type>]
	 * : bug, task, story or epic.
	 * ---
	 * default: task
	 * ---
	 *
	 * [--priority=<priority>]
	 * : lowest, low, medium, high or highest.
	 * ---
	 * default: medium
	 * ---
	 *
	 * [--assignee=<user>]
	 * : Assignee (ID, login or email).
	 *
	 * [--reporter=<user>]
	 * : Reporter (defaults to --user, or user 1).
	 *
	 * [--labels=<labels>]
	 * : Comma-separated labels.
	 *
	 * [--porcelain]
	 * : Output only the new ticket key.
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function create( array $args, array $assoc_args ): void {
		unset( $args );

		$project = $this->projects->find_by_key( $assoc_args['project'] ) ?? WP_CLI::error( 'Unknown project.' );
		$actor   = isset( $assoc_args['reporter'] ) ? Users::resolve( $assoc_args['reporter'] ) : max( 1, get_current_user_id() );

		try {
			$ticket = $this->service->create(
				TicketDraft::from_array(
					[
						'project_id'  => $project->id,
						'title'       => $assoc_args['title'],
						'description' => $assoc_args['description'] ?? '',
						'type'        => $assoc_args['type'] ?? 'task',
						'priority'    => $assoc_args['priority'] ?? 'medium',
						'assignee_id' => isset( $assoc_args['assignee'] ) ? Users::resolve( $assoc_args['assignee'] ) : null,
						'labels'      => $assoc_args['labels'] ?? '',
					]
				),
				$actor
			);
		} catch ( TicketforgeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( get_flag_value( $assoc_args, 'porcelain', false ) ) {
			WP_CLI::log( (string) $ticket->key );
			return;
		}
		WP_CLI::success( sprintf( 'Created %s: %s', $ticket->key, $ticket->title ) );
	}

	/**
	 * Move a ticket to another status (the workflow is enforced).
	 *
	 * ## OPTIONS
	 *
	 * <key>
	 * : Ticket key.
	 *
	 * <status>
	 * : todo, in_progress, in_review or done.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp ticketforge ticket transition WEB-3 in_progress --user=sam
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function transition( array $args, array $assoc_args ): void {
		unset( $assoc_args );

		$ticket = $this->find( $args[0] );
		$to     = Status::tryFrom( $args[1] ) ?? WP_CLI::error( sprintf( 'Unknown status "%s".', $args[1] ) );

		try {
			$ticket = $this->service->transition( $ticket->id, $to, max( 1, get_current_user_id() ) );
		} catch ( TicketforgeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		WP_CLI::success( sprintf( '%s is now %s.', $ticket->key, $ticket->status->label() ) );
	}

	/**
	 * Find a ticket by key or stop.
	 *
	 * @param string $raw_key Key such as WEB-12.
	 */
	private function find( string $raw_key ): Ticket {
		$key = TicketKey::try_parse( $raw_key ) ?? WP_CLI::error( sprintf( '"%s" is not a ticket key.', $raw_key ) );
		try {
			return $this->service->get_by_key( $key );
		} catch ( TicketforgeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Flatten a ticket for format_items().
	 *
	 * @param Ticket $ticket Ticket.
	 * @return array<string, string|int>
	 */
	private function row( Ticket $ticket ): array {
		return [
			'key'      => (string) $ticket->key,
			'title'    => $ticket->title,
			'type'     => $ticket->type->value,
			'status'   => $ticket->status->value,
			'priority' => $ticket->priority->value,
			'assignee' => null === $ticket->assignee_id ? '' : ( get_userdata( $ticket->assignee_id )->user_login ?? '' ),
			'points'   => $ticket->points ?? '',
			'due_date' => $ticket->due_date?->format( 'Y-m-d' ) ?? '',
		];
	}
}
