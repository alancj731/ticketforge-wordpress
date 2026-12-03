<?php
/**
 * Demo data generator.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cli;

use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Project;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Domain\TicketType;
use Ticketforge\Plugin;
use Ticketforge\Security\Roles;

/**
 * Creates realistic demo data for development, screenshots and end-to-end tests.
 *
 * Uses a seeded random generator (mt_srand), so the same seed always produces the
 * same data: handy when a test expects "WEB-3 is assigned to sam".
 */
final class Seeder {

	public const PASSWORD = 'password';

	/**
	 * Demo users: login => [display name, role].
	 */
	public const USERS = [
		'alex'   => [ 'Alex Rivera', Roles::MANAGER ],
		'sam'    => [ 'Sam Chen', Roles::DEVELOPER ],
		'priya'  => [ 'Priya Patel', Roles::DEVELOPER ],
		'jordan' => [ 'Jordan Kim', Roles::REPORTER ],
	];

	/**
	 * Demo projects: key => [name, description].
	 */
	private const PROJECTS = [
		'WEB' => [ 'Website', 'Marketing site and customer dashboard.' ],
		'API' => [ 'Public API', 'REST API used by partners and the mobile app.' ],
		'MOB' => [ 'Mobile App', 'iOS and Android apps.' ],
	];

	private const TITLES = [
		'bug'   => [
			'Checkout button does nothing on Safari',
			'Password reset email is sent twice',
			'Dashboard chart shows wrong totals after midnight',
			'Search returns archived items',
			'Avatar upload fails for PNG files over 2 MB',
			'Session expires while typing a long comment',
			'Date picker ignores the user time zone',
			'500 error when the cart is empty',
			'Push notifications arrive with an empty body',
			'Pagination skips the last page',
		],
		'task'  => [
			'Upgrade PHP to 8.4 on staging',
			'Rotate API keys for the payment provider',
			'Add database index for the orders report',
			'Write runbook for incident response',
			'Clean up unused feature flags',
			'Set up uptime monitoring',
			'Translate onboarding emails into Spanish',
			'Remove the legacy v1 endpoints',
		],
		'story' => [
			'As a customer I can save my cart for later',
			'As an admin I can export users to CSV',
			'As a user I can switch to dark mode',
			'As a partner I can rotate my own API token',
			'As a user I get a weekly summary email',
			'As a support agent I can impersonate a customer safely',
		],
		'epic'  => [
			'Checkout redesign',
			'Self-service billing',
			'Offline mode',
		],
	];

	private const LABELS = [ 'frontend', 'backend', 'performance', 'security', 'ux', 'tech-debt', 'regression', 'accessibility' ];

	/**
	 * Create the seeder.
	 *
	 * @param Plugin $plugin Composition root.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Create everything.
	 *
	 * @param int                    $per_project Tickets per project.
	 * @param int                    $seed        Random seed.
	 * @param callable(string): void $log         Progress output.
	 * @return array{users: int, projects: int, tickets: int}
	 */
	public function run( int $per_project, int $seed, callable $log ): array {
		mt_srand( $seed ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- Reproducible demo data.

		$users    = $this->users();
		$projects = $this->projects( (int) reset( $users ) );
		$log( sprintf( 'Users: %s', implode( ', ', array_keys( $users ) ) ) );

		// Reporters file tickets; managers and developers work on them.
		$assignable = array_values(
			array_intersect_key(
				$users,
				[
					'alex'  => 1,
					'sam'   => 1,
					'priya' => 1,
				]
			)
		);

		$count = 0;
		foreach ( $projects as $project ) {
			$count += $this->tickets( $project, $per_project, array_values( $users ), $assignable );
			$log( sprintf( 'Project %s: %d tickets', $project->key, $per_project ) );
		}

		return [
			'users'    => count( $users ),
			'projects' => count( $projects ),
			'tickets'  => $count,
		];
	}

	/**
	 * Create (or reuse) the demo users.
	 *
	 * @return array<string, int> Login => user ID.
	 * @throws \RuntimeException When WordPress refuses to create a user.
	 */
	private function users(): array {
		$ids = [];
		foreach ( self::USERS as $login => [$name, $role] ) {
			$existing = get_user_by( 'login', $login );
			if ( false !== $existing ) {
				$existing->set_role( $role );
				$ids[ $login ] = $existing->ID;
				continue;
			}
			$id = wp_insert_user(
				[
					'user_login'   => $login,
					'user_pass'    => self::PASSWORD,
					'user_email'   => $login . '@ticketforge.test',
					'display_name' => $name,
					'first_name'   => explode( ' ', $name )[0],
					'role'         => $role,
				]
			);
			if ( is_wp_error( $id ) ) {
				throw new \RuntimeException( $id->get_error_message() );
			}
			$ids[ $login ] = $id;
		}
		return $ids;
	}

	/**
	 * Create (or reuse) the demo projects.
	 *
	 * @param int $lead_id Project lead.
	 * @return list<Project>
	 */
	private function projects( int $lead_id ): array {
		$projects = [];
		foreach ( self::PROJECTS as $key => [$name, $description] ) {
			$projects[] = $this->plugin->projects()->find_by_key( $key )
				?? $this->plugin->projects()->create( $name, $key, $description, $lead_id );
		}
		return $projects;
	}

	/**
	 * Create tickets for one project and move some of them along the workflow.
	 *
	 * @param Project   $project    Project.
	 * @param int       $count      How many.
	 * @param list<int> $users      Possible reporters.
	 * @param list<int> $assignable Possible assignees.
	 */
	private function tickets( Project $project, int $count, array $users, array $assignable ): int {
		$service = $this->plugin->tickets();
		$epics   = [];

		for ( $i = 0; $i < $count; $i++ ) {
			$type  = 0 === $i % 9 ? TicketType::Epic : $this->pick( [ TicketType::Bug, TicketType::Bug, TicketType::Task, TicketType::Story ] );
			$title = $this->pick( self::TITLES[ $type->value ] );
			$due   = mt_rand( 0, 2 ) > 0 ? gmdate( 'Y-m-d', time() + mt_rand( -10, 30 ) * DAY_IN_SECONDS ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Seeded on purpose.

			$ticket = $service->create(
				TicketDraft::from_array(
					[
						'project_id'  => $project->id,
						'title'       => $title,
						'description' => '<p>' . esc_html( $this->description( $type ) ) . '</p>',
						'type'        => $type->value,
						'priority'    => $this->pick( Priority::cases() )->value,
						'assignee_id' => mt_rand( 0, 4 ) > 0 ? $this->pick( $assignable ) : null, // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
						'parent_id'   => TicketType::Epic !== $type && [] !== $epics && mt_rand( 0, 1 ) ? $this->pick( $epics ) : null, // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
						'points'      => TicketType::Epic === $type ? null : $this->pick( [ 1, 2, 3, 5, 8, 13 ] ),
						'due_date'    => $due,
						'labels'      => [ $this->pick( self::LABELS ), $this->pick( self::LABELS ) ],
					]
				),
				$this->pick( $users )
			);

			if ( TicketType::Epic === $type ) {
				$epics[] = $ticket->id;
			}
			$this->advance( $ticket, $this->pick( $assignable ) );
		}

		return $count;
	}

	/**
	 * Walk a ticket a random number of steps along the happy path.
	 *
	 * @param Ticket $ticket Ticket.
	 * @param int    $actor  User moving it.
	 */
	private function advance( Ticket $ticket, int $actor ): void {
		$path  = [ Status::InProgress, Status::InReview, Status::Done ];
		$steps = $this->pick( [ 0, 0, 1, 1, 2, 3 ] );
		for ( $i = 0; $i < $steps; $i++ ) {
			$this->plugin->tickets()->transition( $ticket->id, $path[ $i ], $actor );
		}
	}

	/**
	 * A plausible description.
	 *
	 * @param TicketType $type Type.
	 */
	private function description( TicketType $type ): string {
		return match ( $type ) {
			TicketType::Bug   => 'Steps to reproduce: open the page, perform the action, observe the error. Expected it to work; it does not.',
			TicketType::Task  => 'Small, well-defined piece of work. Done when merged and deployed to staging.',
			TicketType::Story => 'Acceptance criteria: the behaviour works on desktop and mobile, is covered by tests and documented.',
			TicketType::Epic  => 'Groups related stories and tasks. Track progress through its child tickets.',
		};
	}

	/**
	 * Pick a random element.
	 *
	 * @template T
	 * @param array<T> $items Non-empty list.
	 * @return T
	 */
	private function pick( array $items ): mixed {
		$items = array_values( $items );
		return $items[ mt_rand( 0, count( $items ) - 1 ) ]; // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
	}
}
