<?php
/**
 * Seeder integration tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Cli\Seeder;
use Ticketforge\Domain\TicketQuery;

final class SeederTest extends TestCase {

	public function test_creates_users_projects_and_tickets(): void {
		$result = ( new Seeder( $this->plugin() ) )->run( 4, 7, static function (): void {} );

		$this->assertSame(
			[
				'users'    => 4,
				'projects' => 3,
				'tickets'  => 12,
			],
			$result
		);
		$this->assertNotFalse( get_user_by( 'login', 'sam' ) );
		$this->assertNotNull( $this->plugin()->projects()->find_by_key( 'API' ) );
		$this->assertSame( 12, $this->plugin()->ticket_repository()->query( new TicketQuery() )->total );
	}

	public function test_is_safe_to_run_twice(): void {
		$seeder = new Seeder( $this->plugin() );
		$seeder->run( 1, 7, static function (): void {} );
		$seeder->run( 1, 7, static function (): void {} );

		$this->assertCount( 3, $this->plugin()->projects()->all(), 'Projects are reused, not duplicated.' );
		$this->assertSame( 6, $this->plugin()->ticket_repository()->query( new TicketQuery() )->total );
	}
}
