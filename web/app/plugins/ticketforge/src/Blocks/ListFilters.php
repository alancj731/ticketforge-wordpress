<?php
/**
 * Ticket list filters from the query string.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Blocks;

use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Repository\ProjectRepository;

/**
 * Turns ?project=WEB&status=in_progress&assignee=me&q=login&sort=updated&pg=2 into a
 * TicketQuery. Unknown or malformed values are ignored rather than trusted.
 *
 * The parameter names avoid WordPress's own public query vars (paged, s, order, orderby,
 * tf_project...), which would change what WordPress itself queries for the page.
 */
final class ListFilters {

	public const SORTS = [ 'priority', 'updated', 'created', 'due_date' ];

	/**
	 * Create filters.
	 *
	 * @param string $project  Project key ('' = all).
	 * @param string $status   Status value ('' = any).
	 * @param string $priority Priority value ('' = any).
	 * @param string $assignee "me", "none", a user ID or ''.
	 * @param string $search   Search text.
	 * @param string $sort     One of SORTS.
	 * @param int    $page     Page number.
	 */
	public function __construct(
		public readonly string $project = '',
		public readonly string $status = '',
		public readonly string $priority = '',
		public readonly string $assignee = '',
		public readonly string $search = '',
		public readonly string $sort = 'priority',
		public readonly int $page = 1,
	) {
	}

	/**
	 * Read filters from a request's query parameters.
	 *
	 * @param array<string, mixed> $get Usually $_GET.
	 */
	public static function from_request( array $get ): self {
		$text = static fn ( string $name ): string => isset( $get[ $name ] ) && is_string( $get[ $name ] ) ? sanitize_text_field( wp_unslash( $get[ $name ] ) ) : '';

		$project  = strtoupper( $text( 'project' ) );
		$status   = null !== Status::tryFrom( $text( 'status' ) ) ? $text( 'status' ) : '';
		$priority = null !== Priority::tryFrom( $text( 'priority' ) ) ? $text( 'priority' ) : '';
		$assignee = $text( 'assignee' );
		$assignee = in_array( $assignee, [ 'me', 'none' ], true ) || ctype_digit( $assignee ) ? $assignee : '';
		$sort     = in_array( $text( 'sort' ), self::SORTS, true ) ? $text( 'sort' ) : 'priority';

		return new self( $project, $status, $priority, $assignee, mb_substr( $text( 'q' ), 0, 200 ), $sort, max( 1, (int) $text( 'pg' ) ) );
	}

	/**
	 * Build the repository query.
	 *
	 * @param ProjectRepository $projects Project lookup.
	 * @param int               $per_page Page size.
	 */
	public function to_query( ProjectRepository $projects, int $per_page ): TicketQuery {
		$project_id = null;
		if ( '' !== $this->project ) {
			// An unknown project key must give an empty list, not every ticket.
			$project_id = $projects->find_by_key( $this->project )->id ?? -1;
		}

		return new TicketQuery(
			project_id: $project_id,
			statuses: '' === $this->status ? [] : [ Status::from( $this->status ) ],
			priorities: '' === $this->priority ? [] : [ Priority::from( $this->priority ) ],
			assignee_id: match ( true ) {
				'me' === $this->assignee            => get_current_user_id(),
				ctype_digit( $this->assignee ) => (int) $this->assignee,
				default                             => null,
			},
			unassigned: 'none' === $this->assignee,
			search: $this->search,
			order_by: $this->sort,
			descending: 'due_date' !== $this->sort,
			page: $this->page,
			per_page: $per_page,
		);
	}

	/**
	 * The query string for these filters, e.g. for pagination links.
	 *
	 * @return array<string, string|int>
	 */
	public function to_args(): array {
		return array_filter(
			[
				'project'  => $this->project,
				'status'   => $this->status,
				'priority' => $this->priority,
				'assignee' => $this->assignee,
				'q'        => $this->search,
				'sort'     => 'priority' === $this->sort ? '' : $this->sort,
				'pg'       => $this->page > 1 ? $this->page : '',
			],
			static fn ( $value ): bool => '' !== $value
		);
	}
}
