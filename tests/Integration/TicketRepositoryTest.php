<?php
/**
 * TicketRepository query tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketQuery;

final class TicketRepositoryTest extends TestCase {

	/**
	 * Keys of the tickets in a result.
	 *
	 * @param list<Ticket> $tickets Tickets.
	 * @return list<string>
	 */
	private function keys( array $tickets ): array {
		$keys = array_map( static fn ( Ticket $t ): string => (string) $t->key, $tickets );
		sort( $keys );
		return $keys;
	}

	public function test_filters_by_project_status_assignee_and_label(): void {
		$web = $this->make_project( 'WEB' );
		$api = $this->make_project( 'API' );
		$dev = $this->make_user();

		$this->make_ticket(
			$web,
			[
				'assignee_id' => $dev,
				'labels'      => 'frontend',
			]
		); // WEB-1.
		$this->make_ticket( $web, [ 'priority' => 'highest' ] );                        // WEB-2.
		$this->make_ticket( $api, [ 'assignee_id' => $dev ] );                          // API-1.
		$moved = $this->make_ticket( $web );                                             // WEB-3.
		$this->plugin()->tickets()->transition( $moved->id, Status::InProgress, $dev );

		$repo = $this->plugin()->ticket_repository();

		$this->assertSame( [ 'WEB-1', 'WEB-2', 'WEB-3' ], $this->keys( $repo->query( new TicketQuery( project_id: $web->id ) )->items ) );
		$this->assertSame( [ 'WEB-3' ], $this->keys( $repo->query( new TicketQuery( statuses: [ Status::InProgress ] ) )->items ) );
		$this->assertSame( [ 'API-1', 'WEB-1' ], $this->keys( $repo->query( new TicketQuery( assignee_id: $dev ) )->items ) );
		$this->assertSame( [ 'WEB-2', 'WEB-3' ], $this->keys( $repo->query( new TicketQuery( project_id: $web->id, unassigned: true ) )->items ) );
		$this->assertSame( [ 'WEB-2' ], $this->keys( $repo->query( new TicketQuery( priorities: [ Priority::Highest ] ) )->items ) );

		$label = get_term_by( 'name', 'frontend', 'tf_label' );
		$this->assertInstanceOf( \WP_Term::class, $label );
		$this->assertSame( [ 'WEB-1' ], $this->keys( $repo->query( new TicketQuery( label_id: $label->term_id ) )->items ) );
	}

	public function test_search_matches_text_or_exact_key(): void {
		$web = $this->make_project( 'WEB' );
		$this->make_ticket( $web, [ 'title' => 'Login page is slow' ] );
		$this->make_ticket( $web, [ 'title' => 'Add dark mode' ] );

		$repo = $this->plugin()->ticket_repository();

		$this->assertSame( [ 'WEB-1' ], $this->keys( $repo->query( new TicketQuery( search: 'slow' ) )->items ) );
		$this->assertSame( [ 'WEB-2' ], $this->keys( $repo->query( new TicketQuery( search: 'web-2' ) )->items ) );
		// LIKE wildcards in user input are matched literally, not as wildcards.
		$this->assertSame( [], $repo->query( new TicketQuery( search: '%' ) )->items );
	}

	public function test_paginates_and_counts(): void {
		$web = $this->make_project( 'WEB' );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->make_ticket( $web );
		}

		$page = $this->plugin()->ticket_repository()->query( new TicketQuery( order_by: 'number', descending: false, page: 2, per_page: 2 ) );

		$this->assertSame( 5, $page->total );
		$this->assertSame( 3, $page->total_pages() );
		$this->assertSame( [ 'WEB-3', 'WEB-4' ], array_map( static fn ( Ticket $t ): string => (string) $t->key, $page->items ) );
	}

	public function test_counts_by_status_including_empty_columns(): void {
		$web = $this->make_project( 'WEB' );
		$this->make_ticket( $web );
		$ticket = $this->make_ticket( $web );
		$this->plugin()->tickets()->transition( $ticket->id, Status::InProgress, 1 );

		$this->assertSame(
			[
				'todo'        => 1,
				'in_progress' => 1,
				'in_review'   => 0,
				'done'        => 0,
			],
			$this->plugin()->ticket_repository()->count_by_status( $web->id )
		);
	}

	public function test_unknown_sort_columns_fall_back_safely(): void {
		$query = new TicketQuery( order_by: 'post_title; DROP TABLE wp_users', per_page: 1000 );

		$this->assertSame( 'priority', $query->order_by );
		$this->assertSame( TicketQuery::MAX_PER_PAGE, $query->per_page );
	}
}
