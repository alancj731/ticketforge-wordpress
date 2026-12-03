<?php
/**
 * Base class for integration tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Domain\Project;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Plugin;
use WP_UnitTestCase;

/**
 * Shared helpers: quick ways to create projects, users and tickets.
 */
abstract class TestCase extends WP_UnitTestCase {

	/**
	 * The plugin (composition root).
	 */
	protected function plugin(): Plugin {
		return Plugin::instance();
	}

	/**
	 * Create a project.
	 *
	 * @param string $key  Project key.
	 * @param string $name Project name.
	 */
	protected function make_project( string $key = 'WEB', string $name = 'Website' ): Project {
		return $this->plugin()->projects()->create( $name, $key );
	}

	/**
	 * Create a user and return the ID.
	 *
	 * @param string $role Role.
	 */
	protected function make_user( string $role = 'administrator' ): int {
		return self::factory()->user->create( [ 'role' => $role ] );
	}

	/**
	 * Create a ticket through the service.
	 *
	 * @param Project              $project  Project.
	 * @param array<string, mixed> $fields   Extra fields.
	 * @param int                  $actor_id Reporter (defaults to a new admin).
	 */
	protected function make_ticket( Project $project, array $fields = [], int $actor_id = 0 ): Ticket {
		$draft = TicketDraft::from_array(
			$fields + [
				'project_id' => $project->id,
				'title'      => 'A ticket',
			]
		);
		return $this->plugin()->tickets()->create( $draft, $actor_id > 0 ? $actor_id : $this->make_user() );
	}
}
