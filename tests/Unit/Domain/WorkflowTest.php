<?php
/**
 * Workflow tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use Ticketforge\Domain\Exception\InvalidTransition;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Workflow;

final class WorkflowTest extends TestCase {

	/**
	 * Every pair of statuses and whether the default workflow allows the move.
	 *
	 * @return iterable<string, array{Status, Status, bool}>
	 */
	public static function transitions(): iterable {
		yield 'start work' => [ Status::Todo, Status::InProgress, true ];
		yield 'skip straight to done' => [ Status::Todo, Status::Done, false ];
		yield 'send to review' => [ Status::InProgress, Status::InReview, true ];
		yield 'stop work' => [ Status::InProgress, Status::Todo, true ];
		yield 'request changes' => [ Status::InReview, Status::InProgress, true ];
		yield 'approve' => [ Status::InReview, Status::Done, true ];
		yield 'reopen' => [ Status::Done, Status::Todo, true ];
		yield 'done back to review' => [ Status::Done, Status::InReview, false ];
		yield 'no-op' => [ Status::Todo, Status::Todo, false ];
	}

	/**
	 * Check one transition against the default workflow.
	 *
	 * @dataProvider transitions
	 *
	 * @param Status $from     Current status.
	 * @param Status $to       Requested status.
	 * @param bool   $expected Whether the move is allowed.
	 */
	public function test_default_transitions( Status $from, Status $to, bool $expected ): void {
		$this->assertSame( $expected, Workflow::default()->can_transition( $from, $to ) );
	}

	public function test_assert_transition_throws_a_descriptive_exception(): void {
		try {
			Workflow::default()->assert_transition( Status::Todo, Status::Done );
			$this->fail( 'Expected InvalidTransition.' );
		} catch ( InvalidTransition $e ) {
			$this->assertSame( Status::Todo, $e->from );
			$this->assertSame( Status::Done, $e->to );
			$this->assertStringContainsString( 'To Do', $e->getMessage() );
		}
	}

	public function test_custom_workflows_ignore_unknown_statuses_and_self_loops(): void {
		$workflow = Workflow::from_array(
			[
				'todo'     => [ 'done', 'todo', 'archived' ],
				'archived' => [ 'todo' ],
			]
		);

		$this->assertSame( [ Status::Done ], $workflow->allowed_from( Status::Todo ) );
		$this->assertSame( [], $workflow->allowed_from( Status::Done ) );
		$this->assertSame( [ 'todo' => [ 'done' ] ], $workflow->to_array() );
	}

	public function test_default_rules_export_matches_the_constant(): void {
		$this->assertSame( Workflow::DEFAULT_TRANSITIONS, Workflow::default()->to_array() );
	}
}
