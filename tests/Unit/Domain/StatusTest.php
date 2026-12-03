<?php
/**
 * Status enum tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketType;

final class StatusTest extends TestCase {

	public function test_values_round_trip_through_the_database_representation(): void {
		foreach ( Status::cases() as $status ) {
			$this->assertSame( $status, Status::from( $status->value ) );
		}
	}

	public function test_unknown_values_are_rejected_safely(): void {
		$this->assertNull( Status::tryFrom( 'archived' ) );
	}

	public function test_only_done_is_closed(): void {
		$this->assertTrue( Status::Done->is_closed() );
		$this->assertFalse( Status::InReview->is_closed() );
	}

	public function test_board_order_contains_every_status_once(): void {
		$this->assertSame( Status::cases(), Status::ordered() );
		$this->assertSame( [ 'todo', 'in_progress', 'in_review', 'done' ], array_keys( Status::options() ) );
	}

	public function test_priority_weights_are_ordered_and_reversible(): void {
		$weights = array_map( static fn ( Priority $p ): int => $p->weight(), Priority::cases() );
		$this->assertSame( [ 1, 2, 3, 4, 5 ], $weights );
		$this->assertSame( Priority::High, Priority::from_weight( 4 ) );
	}

	public function test_priority_from_invalid_weight_throws(): void {
		$this->expectException( \ValueError::class );
		Priority::from_weight( 9 );
	}

	public function test_only_epics_can_have_children(): void {
		$this->assertTrue( TicketType::Epic->can_have_children() );
		$this->assertFalse( TicketType::Bug->can_have_children() );
	}
}
