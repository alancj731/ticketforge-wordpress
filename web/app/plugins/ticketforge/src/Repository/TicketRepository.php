<?php
/**
 * Ticket storage.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Repository;

use Ticketforge\Database\Tables;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\ResultPage;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketKey;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Domain\TicketType;
use Ticketforge\PostType\LabelTaxonomy;
use Ticketforge\PostType\ProjectTaxonomy;
use Ticketforge\PostType\TicketPostType;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- This class *is* the data layer for a custom table.

/**
 * Reads and writes ticket rows, joining wp_posts for the title and description.
 *
 * SQL safety rules used throughout:
 *  - every value goes through $wpdb->prepare() placeholders (%d, %s), never string concatenation;
 *  - table names use the %i (identifier) placeholder;
 *  - things that cannot be placeholders (ORDER BY column, ASC/DESC) come from a whitelist.
 *
 * Caching ("last changed" pattern): list queries and counts are cached in the object cache
 * (Redis in production) under keys that include a "last changed" stamp. Every write
 * updates the stamp, so all old entries are simply never read again: no need to find and
 * delete them, and Redis evicts them by itself.
 */
final class TicketRepository {

	/**
	 * ORDER BY whitelist: public name => SQL expression.
	 */
	public const CACHE_GROUP = 'ticketforge_tickets';

	private const ORDER_COLUMNS = [
		'priority' => 't.priority',
		'updated'  => 't.updated_at',
		'created'  => 't.created_at',
		'number'   => 't.number',
		'due_date' => 't.due_date',
	];

	/**
	 * Create the repository.
	 *
	 * @param \wpdb  $db     Database connection.
	 * @param Tables $tables Table names.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Tables $tables ) {
	}

	/**
	 * Insert the structured fields of a new ticket.
	 *
	 * @param array<string, int|string|null> $row Column => value.
	 * @throws \RuntimeException On database errors.
	 */
	public function insert( array $row ): void {
		$ok = $this->db->insert( $this->tables->tickets, $row, $this->formats( $row ) );
		if ( false === $ok ) {
			throw new \RuntimeException( 'Could not save ticket: ' . $this->db->last_error );
		}
		self::touch();
	}

	/**
	 * Update some columns of a ticket.
	 *
	 * @param int                            $post_id Ticket post ID.
	 * @param array<string, int|string|null> $changes Column => value.
	 * @throws \RuntimeException On database errors.
	 */
	public function update( int $post_id, array $changes ): void {
		if ( [] === $changes ) {
			return;
		}
		$ok = $this->db->update( $this->tables->tickets, $changes, [ 'post_id' => $post_id ], $this->formats( $changes ), [ '%d' ] );
		if ( false === $ok ) {
			throw new \RuntimeException( 'Could not update ticket: ' . $this->db->last_error );
		}
		self::touch();
	}

	/**
	 * Change the status only if it still has the value we read earlier
	 * (optimistic concurrency: returns false if someone else got there first).
	 *
	 * @param int    $post_id Ticket post ID.
	 * @param Status $from    Status we expect it to have.
	 * @param Status $to      New status.
	 */
	public function compare_and_set_status( int $post_id, Status $from, Status $to ): bool {
		$affected = $this->db->query(
			(string) $this->db->prepare(
				'UPDATE %i SET status = %s, updated_at = %s WHERE post_id = %d AND status = %s',
				$this->tables->tickets,
				$to->value,
				gmdate( 'Y-m-d H:i:s' ),
				$post_id,
				$from->value
			)
		);
		self::touch();
		return 1 === $affected;
	}

	/**
	 * Delete a ticket row.
	 *
	 * @param int $post_id Ticket post ID.
	 */
	public function delete( int $post_id ): void {
		$this->db->delete( $this->tables->tickets, [ 'post_id' => $post_id ], [ '%d' ] );
		self::touch();
	}

	/**
	 * Mark cached lists and counts as outdated.
	 */
	public static function touch(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Cache-aside helper: return the cached value for this key and stamp, or compute it.
	 *
	 * @template T
	 * @param string        $key     Key (without the stamp).
	 * @param callable(): T $compute Produces the value on a miss.
	 * @return T
	 */
	private function remember( string $key, callable $compute ): mixed {
		$full   = $key . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$cached = wp_cache_get( $full, self::CACHE_GROUP, false, $found );
		if ( $found ) {
			return $cached;
		}
		$value = $compute();
		wp_cache_set( $full, $value, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $value;
	}

	/**
	 * Whether a row exists for this post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function exists( int $post_id ): bool {
		return null !== $this->db->get_var(
			$this->db->prepare( 'SELECT post_id FROM %i WHERE post_id = %d', $this->tables->tickets, $post_id )
		);
	}

	/**
	 * Find a ticket by post ID.
	 *
	 * @param int $post_id Post ID.
	 */
	public function find( int $post_id ): ?Ticket {
		$rows = $this->select( (string) $this->db->prepare( 't.post_id = %d', $post_id ), '', 1, 0 );
		return $rows[0] ?? null;
	}

	/**
	 * Load many tickets at once (e.g. every row of an admin list page) in a single query.
	 *
	 * @param array<int> $post_ids Post IDs.
	 * @return array<int, Ticket> Post ID => ticket (missing IDs are skipped).
	 */
	public function find_many( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( [] === $post_ids ) {
			return [];
		}
		$tickets = [];
		foreach ( $this->select( $this->in( 't.post_id', $post_ids ), '', count( $post_ids ), 0 ) as $ticket ) {
			$tickets[ $ticket->id ] = $ticket;
		}
		return $tickets;
	}

	/**
	 * Find a ticket by project and number (WEB-42 => project WEB, number 42).
	 *
	 * @param int $project_id Project term ID.
	 * @param int $number     Ticket number.
	 */
	public function find_by_number( int $project_id, int $number ): ?Ticket {
		$rows = $this->select( (string) $this->db->prepare( 't.project_id = %d AND t.number = %d', $project_id, $number ), '', 1, 0 );
		return $rows[0] ?? null;
	}

	/**
	 * Search tickets.
	 *
	 * @param TicketQuery $query Criteria.
	 * @return ResultPage<Ticket>
	 */
	public function query( TicketQuery $query ): ResultPage {
		return $this->remember( 'query:' . md5( serialize( $query ) ), fn (): ResultPage => $this->run_query( $query ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed, never unserialized.
	}

	/**
	 * Run a list query against the database.
	 *
	 * @param TicketQuery $query Filters.
	 * @return ResultPage<Ticket>
	 */
	private function run_query( TicketQuery $query ): ResultPage {
		$where = $this->where( $query );

		$direction = $query->descending ? 'DESC' : 'ASC';
		$order     = self::ORDER_COLUMNS[ $query->order_by ] . ' ' . $direction . ', t.number DESC';

		$offset = ( $query->page - 1 ) * $query->per_page;
		$items  = $this->select( $where, $order, $query->per_page, $offset );

		$total = (int) $this->db->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built from prepare()d fragments.
			$this->db->prepare( "SELECT COUNT(*) FROM %i t INNER JOIN %i p ON p.ID = t.post_id WHERE {$where}", $this->tables->tickets, $this->db->posts )
		);

		return new ResultPage( $items, $total, $query->page, $query->per_page );
	}

	/**
	 * Count tickets per status for a project (for board column headers and stats).
	 *
	 * @param int|null $project_id Project, or null for all projects.
	 * @return array<string, int> Status value => count, including zeros.
	 */
	public function count_by_status( ?int $project_id = null ): array {
		return $this->remember( 'counts:' . (int) $project_id, fn (): array => $this->run_count_by_status( $project_id ) );
	}

	/**
	 * Count tickets per status in the database.
	 *
	 * @param int|null $project_id Project, or null for all projects.
	 * @return array<string, int>
	 */
	private function run_count_by_status( ?int $project_id ): array {
		$where = "p.post_status = 'publish'";
		if ( null !== $project_id ) {
			$where .= (string) $this->db->prepare( ' AND t.project_id = %d', $project_id );
		}

		/**
		 * Rows of status + count.
		 *
		 * @var list<array{status: string, total: string}> $rows
		 */
		$rows = $this->db->get_results(
			$this->db->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is built from prepare()d fragments.
				"SELECT t.status, COUNT(*) AS total FROM %i t INNER JOIN %i p ON p.ID = t.post_id WHERE {$where} GROUP BY t.status",
				$this->tables->tickets,
				$this->db->posts
			),
			ARRAY_A
		);

		$counts = array_fill_keys( array_map( static fn ( Status $s ): string => $s->value, Status::ordered() ), 0 );
		foreach ( $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['total'];
		}
		return $counts;
	}

	/**
	 * Build the WHERE clause for a query. Each fragment is prepared on its own.
	 *
	 * @param TicketQuery $query Criteria.
	 */
	private function where( TicketQuery $query ): string {
		$db    = $this->db;
		$parts = [ "p.post_status = 'publish'" ];

		if ( null !== $query->project_id ) {
			$parts[] = (string) $db->prepare( 't.project_id = %d', $query->project_id );
		}
		if ( [] !== $query->statuses ) {
			$parts[] = $this->in( 't.status', array_map( static fn ( Status $s ): string => $s->value, $query->statuses ) );
		}
		if ( [] !== $query->types ) {
			$parts[] = $this->in( 't.type', array_map( static fn ( TicketType $t ): string => $t->value, $query->types ) );
		}
		if ( [] !== $query->priorities ) {
			$parts[] = $this->in( 't.priority', array_map( static fn ( Priority $p ): int => $p->weight(), $query->priorities ) );
		}
		if ( $query->unassigned ) {
			$parts[] = 't.assignee_id IS NULL';
		} elseif ( null !== $query->assignee_id ) {
			$parts[] = (string) $db->prepare( 't.assignee_id = %d', $query->assignee_id );
		}
		if ( null !== $query->reporter_id ) {
			$parts[] = (string) $db->prepare( 't.reporter_id = %d', $query->reporter_id );
		}
		if ( null !== $query->parent_id ) {
			$parts[] = (string) $db->prepare( 't.parent_id = %d', $query->parent_id );
		}
		if ( $query->open_only ) {
			$parts[] = (string) $db->prepare( 't.status <> %s', Status::Done->value );
		}
		if ( null !== $query->due_before ) {
			$parts[] = (string) $db->prepare( 't.due_date IS NOT NULL AND t.due_date < %s', $query->due_before );
		}
		if ( null !== $query->label_id ) {
			$parts[] = (string) $db->prepare(
				't.post_id IN (SELECT tr.object_id FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tt.term_id = %d)',
				$db->term_relationships,
				$db->term_taxonomy,
				LabelTaxonomy::TAXONOMY,
				$query->label_id
			);
		}
		if ( '' !== $query->search ) {
			$parts[] = $this->search( $query->search );
		}

		return implode( ' AND ', $parts );
	}

	/**
	 * Search condition: an exact key ("WEB-42") or text in the title/description.
	 *
	 * @param string $search Search text.
	 */
	private function search( string $search ): string {
		$key = TicketKey::try_parse( $search );
		if ( null !== $key ) {
			return (string) $this->db->prepare(
				't.number = %d AND t.project_id IN (SELECT term_id FROM %i WHERE meta_key = %s AND meta_value = %s)',
				$key->number,
				$this->db->termmeta,
				ProjectTaxonomy::META_KEY,
				$key->project_key
			);
		}

		// esc_like() escapes % and _ so they are matched literally.
		$like = '%' . $this->db->esc_like( $search ) . '%';
		return (string) $this->db->prepare( '(p.post_title LIKE %s OR p.post_content LIKE %s)', $like, $like );
	}

	/**
	 * "column IN (...)" with one placeholder per value.
	 *
	 * @param string           $column SQL column (trusted, never user input).
	 * @param list<string|int> $values Values.
	 */
	private function in( string $column, array $values ): string {
		$placeholders = implode( ', ', array_fill( 0, count( $values ), is_int( $values[0] ?? null ) ? '%d' : '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders generated above.
		return (string) $this->db->prepare( "{$column} IN ({$placeholders})", ...$values );
	}

	/**
	 * Run the SELECT and turn rows into Ticket objects.
	 *
	 * @param string $where  Prepared WHERE clause.
	 * @param string $order  Whitelisted ORDER BY clause ('' for none).
	 * @param int    $limit  Max rows.
	 * @param int    $offset Rows to skip.
	 * @return list<Ticket>
	 */
	private function select( string $where, string $order, int $limit, int $offset ): array {
		$order_sql = '' === $order ? '' : "ORDER BY {$order}";

		/**
		 * Joined rows.
		 *
		 * @var list<array<string, string|null>> $rows
		 */
		$rows = $this->db->get_results(
			$this->db->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where/$order_sql are prepared or whitelisted.
				"SELECT t.*, p.post_title, p.post_content, pk.meta_value AS project_key
				FROM %i t
				INNER JOIN %i p ON p.ID = t.post_id
				LEFT JOIN %i pk ON pk.term_id = t.project_id AND pk.meta_key = %s
				WHERE {$where} {$order_sql}
				LIMIT %d OFFSET %d",
				$this->tables->tickets,
				$this->db->posts,
				$this->db->termmeta,
				ProjectTaxonomy::META_KEY,
				$limit,
				$offset
			),
			ARRAY_A
		);

		if ( [] === $rows ) {
			return [];
		}

		// Load every ticket's labels in ONE query instead of one per ticket (avoids N+1 queries).
		$ids = array_map( static fn ( array $row ): int => (int) $row['post_id'], $rows );
		update_object_term_cache( $ids, TicketPostType::POST_TYPE );

		return array_map( [ $this, 'hydrate' ], $rows );
	}

	/**
	 * Build a Ticket from a joined row.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	private function hydrate( array $row ): Ticket {
		$utc     = new \DateTimeZone( 'UTC' );
		$post_id = (int) $row['post_id'];

		$labels = get_the_terms( $post_id, LabelTaxonomy::TAXONOMY );
		$labels = is_array( $labels ) ? array_map( static fn ( \WP_Term $t ): string => $t->name, $labels ) : [];
		sort( $labels );

		return new Ticket(
			id: $post_id,
			key: new TicketKey( (string) $row['project_key'], (int) $row['number'] ),
			project_id: (int) $row['project_id'],
			title: (string) $row['post_title'],
			description: (string) $row['post_content'],
			type: TicketType::tryFrom( (string) $row['type'] ) ?? TicketType::Task,
			status: Status::tryFrom( (string) $row['status'] ) ?? Status::Todo,
			priority: Priority::from_weight( max( 1, min( 5, (int) $row['priority'] ) ) ),
			assignee_id: null === $row['assignee_id'] ? null : (int) $row['assignee_id'],
			reporter_id: (int) $row['reporter_id'],
			parent_id: null === $row['parent_id'] ? null : (int) $row['parent_id'],
			points: null === $row['points'] ? null : (int) $row['points'],
			due_date: null === $row['due_date'] ? null : new \DateTimeImmutable( $row['due_date'], $utc ),
			created_at: new \DateTimeImmutable( (string) $row['created_at'], $utc ),
			updated_at: new \DateTimeImmutable( (string) $row['updated_at'], $utc ),
			labels: $labels,
		);
	}

	/**
	 * $wpdb format strings for a row: %d for integers, %s otherwise.
	 *
	 * @param array<string, int|string|null> $row Row.
	 * @return list<string>
	 */
	private function formats( array $row ): array {
		return array_values( array_map( static fn ( mixed $value ): string => is_int( $value ) ? '%d' : '%s', $row ) );
	}
}
