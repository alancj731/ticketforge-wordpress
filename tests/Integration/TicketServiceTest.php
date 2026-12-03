<?php
/**
 * TicketService integration tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Domain\ActivityEntry;
use Ticketforge\Domain\Exception\InvalidTransition;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketChanges;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Domain\TicketKey;
use Ticketforge\Domain\TicketType;

final class TicketServiceTest extends TestCase {

	public function test_creates_tickets_with_sequential_keys_per_project(): void {
		$web = $this->make_project( 'WEB' );
		$api = $this->make_project( 'API', 'Public API' );

		$first  = $this->make_ticket( $web );
		$second = $this->make_ticket( $web );
		$other  = $this->make_ticket( $api );

		$this->assertSame( 'WEB-1', (string) $first->key );
		$this->assertSame( 'WEB-2', (string) $second->key );
		$this->assertSame( 'API-1', (string) $other->key );
	}

	public function test_create_stores_every_field(): void {
		$project  = $this->make_project();
		$assignee = $this->make_user( 'editor' );
		$reporter = $this->make_user();

		$ticket = $this->make_ticket(
			$project,
			[
				'title'       => '  Checkout   button is broken  ',
				'description' => '<p>Steps</p><script>alert(1)</script>',
				'type'        => 'bug',
				'priority'    => 'high',
				'assignee_id' => $assignee,
				'points'      => '5',
				'due_date'    => '2030-01-31',
				'labels'      => 'Frontend, payments',
			],
			$reporter
		);

		$this->assertSame( 'Checkout button is broken', $ticket->title );
		$this->assertStringNotContainsString( '<script>', $ticket->description, 'Descriptions are sanitised with wp_kses_post().' );
		$this->assertSame( TicketType::Bug, $ticket->type );
		$this->assertSame( Status::Todo, $ticket->status );
		$this->assertSame( Priority::High, $ticket->priority );
		$this->assertSame( $assignee, $ticket->assignee_id );
		$this->assertSame( $reporter, $ticket->reporter_id );
		$this->assertSame( 5, $ticket->points );
		$this->assertSame( '2030-01-31', $ticket->due_date?->format( 'Y-m-d' ) );
		$this->assertSame( [ 'frontend', 'payments' ], $ticket->labels );
		$this->assertTrue( has_term( $project->id, 'tf_project', $ticket->id ) );
	}

	public function test_lookup_by_key(): void {
		$project = $this->make_project( 'OPS' );
		$ticket  = $this->make_ticket( $project );

		$found = $this->plugin()->tickets()->get_by_key( TicketKey::parse( 'ops-1' ) );

		$this->assertSame( $ticket->id, $found->id );
	}

	public function test_rejects_unknown_project_and_assignee(): void {
		try {
			$this->plugin()->tickets()->create(
				TicketDraft::from_array(
					[
						'project_id' => 999999,
						'title'      => 'x',
					]
				),
				1
			);
			$this->fail( 'Expected ValidationFailed' );
		} catch ( ValidationFailed $e ) {
			$this->assertArrayHasKey( 'project_id', $e->errors );
		}

		$this->expectException( ValidationFailed::class );
		$this->make_ticket( $this->make_project(), [ 'assignee_id' => 999999 ] );
	}

	public function test_parent_must_be_an_epic_in_the_same_project(): void {
		$web  = $this->make_project( 'WEB' );
		$epic = $this->make_ticket( $web, [ 'type' => 'epic' ] );
		$task = $this->make_ticket( $web );

		$child = $this->make_ticket( $web, [ 'parent_id' => $epic->id ] );
		$this->assertSame( $epic->id, $child->parent_id );

		$this->expectException( ValidationFailed::class );
		$this->make_ticket( $web, [ 'parent_id' => $task->id ] );
	}

	public function test_update_logs_one_activity_entry_per_changed_field(): void {
		$project  = $this->make_project();
		$ticket   = $this->make_ticket( $project, [ 'priority' => 'low' ] );
		$assignee = $this->make_user();
		$actor    = $this->make_user();

		$updated = $this->plugin()->tickets()->update(
			$ticket->id,
			TicketChanges::from_array(
				[
					'priority'    => 'highest',
					'assignee_id' => $assignee,
					'title'       => $ticket->title, // Unchanged: must not be logged.
				]
			),
			$actor
		);

		$this->assertSame( Priority::Highest, $updated->priority );
		$this->assertSame( $assignee, $updated->assignee_id );

		$entries = $this->plugin()->activity_repository()->for_ticket( $ticket->id );
		$fields  = array_map( static fn ( ActivityEntry $e ): ?string => $e->field, $entries );
		sort( $fields );
		$this->assertSame( [ null, 'assignee_id', 'priority' ], $fields, 'created + two updates' );

		$priority_entry = array_values( array_filter( $entries, static fn ( ActivityEntry $e ): bool => 'priority' === $e->field ) )[0];
		$this->assertSame( 'low', $priority_entry->old_value );
		$this->assertSame( 'highest', $priority_entry->new_value );
		$this->assertSame( $actor, $priority_entry->user_id );
	}

	public function test_update_can_clear_optional_fields(): void {
		$ticket = $this->make_ticket(
			$this->make_project(),
			[
				'assignee_id' => $this->make_user(),
				'points'      => 3,
			]
		);

		$updated = $this->plugin()->tickets()->update(
			$ticket->id,
			TicketChanges::from_array(
				[
					'assignee_id' => null,
					'points'      => '',
				]
			),
			1
		);

		$this->assertNull( $updated->assignee_id );
		$this->assertNull( $updated->points );
	}

	public function test_hooks_fire_after_changes(): void {
		$created     = new \MockAction();
		$transitions = new \MockAction();
		add_action( 'ticketforge/ticket/created', [ $created, 'action' ] );
		add_action( 'ticketforge/ticket/transitioned', [ $transitions, 'action' ], 10, 4 );

		$ticket = $this->make_ticket( $this->make_project() );
		$this->plugin()->tickets()->transition( $ticket->id, Status::InProgress, 1 );

		$this->assertSame( 1, $created->get_call_count() );
		$this->assertSame( 1, $transitions->get_call_count() );
		$args = $transitions->get_args()[0];
		$this->assertSame( Status::Todo, $args[1] );
		$this->assertSame( Status::InProgress, $args[2] );
	}

	public function test_transitions_follow_the_workflow(): void {
		$ticket  = $this->make_ticket( $this->make_project() );
		$service = $this->plugin()->tickets();

		$this->assertSame( Status::InProgress, $service->transition( $ticket->id, Status::InProgress, 1 )->status );
		$this->assertSame( Status::InReview, $service->transition( $ticket->id, Status::InReview, 1 )->status );

		$this->expectException( InvalidTransition::class );
		$service->transition( $ticket->id, Status::Todo, 1 );
	}

	public function test_failed_creation_rolls_back_everything(): void {
		$project = $this->make_project();
		$this->make_ticket( $project );

		// Simulate a crash halfway through: after the post is inserted, before we finish.
		$boom = static function (): void {
			throw new \RuntimeException( 'boom' );
		};
		add_action( 'set_object_terms', $boom );

		try {
			$this->make_ticket( $project, [ 'title' => 'Doomed' ] );
			$this->fail( 'Expected the exception to propagate.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		remove_action( 'set_object_terms', $boom );

		$this->assertSame(
			[],
			get_posts(
				[
					'post_type'   => 'tf_ticket',
					'title'       => 'Doomed',
					'post_status' => 'any',
				]
			)
		);
		// The ticket number was not burned: the next ticket is WEB-2, not WEB-3.
		$this->assertSame( 'WEB-2', (string) $this->make_ticket( $project )->key );
	}

	public function test_deleting_the_post_cleans_up_custom_tables(): void {
		$ticket = $this->make_ticket( $this->make_project() );

		$this->plugin()->tickets()->delete( $ticket->id );

		$this->assertFalse( $this->plugin()->ticket_repository()->exists( $ticket->id ) );
		$this->assertSame( [], $this->plugin()->activity_repository()->for_ticket( $ticket->id ) );
	}
}
