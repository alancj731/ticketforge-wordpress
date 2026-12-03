<?php
/**
 * Block render and front-end form tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Blocks\ListFilters;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Status;
use Ticketforge\Frontend\FormHandler;
use Ticketforge\Security\Roles;

final class BlocksTest extends TestCase {

	/**
	 * Render a block's render.php straight from the source folder (no npm build needed).
	 *
	 * @param string               $name       Block folder.
	 * @param array<string, mixed> $attributes Attributes.
	 * @param int                  $post_id    Context post ID.
	 */
	private function render( string $name, array $attributes = [], int $post_id = 0 ): string {
		$block = (object) [ 'context' => [ 'postId' => $post_id ] ];
		ob_start();
		( static function () use ( $name, $attributes, $block ): void {
			include dirname( __DIR__, 2 ) . "/web/app/plugins/ticketforge/blocks/{$name}/render.php";
		} )();
		return (string) ob_get_clean();
	}

	private function form_handler(): FormHandler {
		$plugin = $this->plugin();
		return new FormHandler( $plugin->tickets(), $plugin->comments(), $plugin->projects(), $plugin->rate_limiter(), $plugin->watching() );
	}

	public function test_board_shows_cards_in_status_columns_with_allowed_moves(): void {
		$project = $this->make_project();
		$todo    = $this->make_ticket( $project, [ 'title' => 'Still to do' ] );
		$moving  = $this->make_ticket( $project, [ 'title' => 'Being built' ] );
		$this->plugin()->tickets()->transition( $moving->id, Status::InProgress, 1 );
		wp_set_current_user( $this->make_user( Roles::DEVELOPER ) );

		$html = $this->render( 'board', [ 'project' => 'WEB' ] );

		$this->assertStringContainsString( 'data-wp-interactive="ticketforge/board"', $html );
		$this->assertSame( 4, substr_count( $html, 'class="tf-board__column ' ) );
		$this->assertStringContainsString( 'Still to do', $html );
		$this->assertSame( 2, substr_count( $html, 'draggable="true"' ) );
		// A To Do card may only move to In Progress.
		$todo_card = substr( $html, (int) strpos( $html, (string) $todo->key ), 3000 );
		$this->assertStringContainsString( 'value="in_progress"', $todo_card );
		$this->assertStringNotContainsString( 'value="done"', $todo_card );
	}

	public function test_reporters_see_the_board_but_cannot_move_cards(): void {
		$this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( Roles::REPORTER ) );

		$html = $this->render( 'board', [ 'project' => 'WEB' ] );

		$this->assertStringContainsString( 'draggable="false"', $html );
		$this->assertStringNotContainsString( 'tf-card__move', $html );
	}

	public function test_blocks_render_nothing_for_people_without_access(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( 0 );

		$this->assertSame( '', trim( $this->render( 'board', [ 'project' => 'WEB' ] ) ) );
		$this->assertSame( '', trim( $this->render( 'ticket-list' ) ) );
		$this->assertSame( '', trim( $this->render( 'ticket-details', [], $ticket->id ) ) );
		$this->assertSame( '', trim( $this->render( 'create-ticket' ) ) );
	}

	public function test_activity_block_shows_comments_inside_the_history(): void {
		$ticket    = $this->make_ticket( $this->make_project() );
		$developer = $this->make_user( Roles::DEVELOPER );
		$this->plugin()->comments()->add( $ticket, 'Reproduced on <em>staging</em>', $developer );
		wp_set_current_user( $developer );

		$html = $this->render( 'ticket-activity', [], $ticket->id );

		$this->assertStringContainsString( 'Reproduced on <em>staging</em>', $html );
		$this->assertStringContainsString( 'created the ticket', $html );
		$this->assertStringContainsString( 'name="action" value="ticketforge_comment"', $html );
	}

	public function test_details_block_flags_overdue_tickets_and_offers_allowed_moves(): void {
		$ticket = $this->make_ticket(
			$this->make_project(),
			[
				'due_date' => '2020-01-31',
				'points'   => 5,
				'labels'   => [ 'billing' ],
			]
		);
		wp_set_current_user( $this->make_user( Roles::MANAGER ) );

		$html = $this->render( 'ticket-details', [], $ticket->id );

		$this->assertStringContainsString( 'tf-overdue', $html );
		$this->assertStringContainsString( 'billing', $html );
		$this->assertStringContainsString( 'name="status" value="in_progress"', $html );
		$this->assertStringNotContainsString( 'name="status" value="done"', $html );
	}

	public function test_list_filters_ignore_garbage_and_unknown_projects_match_nothing(): void {
		$this->make_ticket( $this->make_project() );

		$filters = ListFilters::from_request(
			[
				'project'  => 'nope',
				'status'   => 'exploded',
				'assignee' => '1 OR 1=1',
				'sort'     => 'password',
				'pg'       => '-3',
			]
		);

		$this->assertSame( '', $filters->status );
		$this->assertSame( '', $filters->assignee );
		$this->assertSame( 'priority', $filters->sort );
		$this->assertSame( 1, $filters->page );
		$this->assertSame( 0, $this->plugin()->ticket_repository()->query( $filters->to_query( $this->plugin()->projects(), 25 ) )->total );
	}

	public function test_the_create_form_files_a_ticket_with_labels(): void {
		$this->make_project( 'OPS', 'Operations' );
		$reporter = $this->make_user( Roles::REPORTER );

		$ticket = $this->form_handler()->create(
			[
				'project'  => 'ops',
				'title'    => 'VPN drops every hour',
				'type'     => 'bug',
				'priority' => 'high',
				'labels'   => 'network, vpn ,',
			],
			$reporter
		);

		$this->assertSame( 'OPS-1', (string) $ticket->key );
		$this->assertSame( $reporter, $ticket->reporter_id );
		$this->assertEqualsCanonicalizing( [ 'network', 'vpn' ], $ticket->labels );
	}

	public function test_the_create_form_reports_a_missing_project(): void {
		$this->expectException( ValidationFailed::class );

		$this->form_handler()->create( [ 'title' => 'Orphan' ], $this->make_user() );
	}
}
