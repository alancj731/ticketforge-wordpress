<?php
/**
 * REST API integration tests.
 *
 * These dispatch real requests through WordPress's REST server (no HTTP involved), so
 * routing, argument validation, permission callbacks and handlers are all exercised.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Security\Roles;
use Ticketforge\Service\CommentService;
use WP_REST_Request;
use WP_REST_Response;

final class RestApiTest extends TestCase {

	private const BASE = '/ticketforge/v1';

	public function set_up(): void {
		parent::set_up();
		// Start each test with a fresh REST server so routes are registered from scratch.
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Route below the namespace.
	 * @param array<string, mixed> $params Query (GET) or JSON body parameters.
	 */
	private function request( string $method, string $path, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, self::BASE . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( [] !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_do_request( $request );
	}

	public function test_health_is_public_and_ok(): void {
		$response = $this->request( 'GET', '/health' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'ok', $response->get_data()['status'] );
	}

	public function test_anonymous_users_cannot_read_tickets(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->request( 'GET', '/tickets' )->get_status() );
		$this->assertSame( 401, $this->request( 'GET', '/projects' )->get_status() );
	}

	public function test_create_returns_201_with_location_and_key(): void {
		$this->make_project( 'API', 'Public API' );
		wp_set_current_user( $this->make_user( Roles::REPORTER ) );

		$response = $this->request(
			'POST',
			'/tickets',
			[
				'project'  => 'api',
				'title'    => 'Export times out',
				'type'     => 'bug',
				'priority' => 'high',
				'labels'   => [ 'backend' ],
			]
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'API-1', $response->get_data()['key'] );
		$this->assertStringEndsWith( '/ticketforge/v1/tickets/API-1', $response->get_headers()['Location'] );
		$this->assertSame( [ 'backend' ], $response->get_data()['labels'] );
	}

	public function test_schema_validation_rejects_bad_input_before_our_code_runs(): void {
		$this->make_project( 'API' );
		wp_set_current_user( $this->make_user() );

		$response = $this->request(
			'POST',
			'/tickets',
			[
				'project'  => 'API',
				'title'    => 'x',
				'priority' => 'urgent',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function test_domain_validation_errors_become_400_with_field_messages(): void {
		wp_set_current_user( $this->make_user() );

		$response = $this->request(
			'POST',
			'/tickets',
			[
				'project' => 'NOPE',
				'title'   => 'x',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'project', $response->get_data()['data']['params'] );
	}

	public function test_illegal_transition_is_422(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( Roles::MANAGER ) );

		$response = $this->request( 'POST', "/tickets/{$ticket->key}/transition", [ 'status' => 'done' ] );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'todo', $response->get_data()['data']['from'] );
	}

	public function test_legal_transition_updates_status_and_allowed_transitions(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( Roles::DEVELOPER ) );

		$response = $this->request( 'POST', "/tickets/{$ticket->key}/transition", [ 'status' => 'in_progress' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'in_progress', $response->get_data()['status'] );
		$this->assertSame( [ 'todo', 'in_review' ], $response->get_data()['allowed_transitions'] );
	}

	public function test_reporters_cannot_move_or_assign_tickets(): void {
		$reporter = $this->make_user( Roles::REPORTER );
		$ticket   = $this->make_ticket( $this->make_project(), [], $reporter );
		wp_set_current_user( $reporter );

		$this->assertSame( 403, $this->request( 'POST', "/tickets/{$ticket->key}/transition", [ 'status' => 'in_progress' ] )->get_status() );
		$this->assertSame( 403, $this->request( 'PATCH', "/tickets/{$ticket->key}", [ 'assignee_id' => $reporter ] )->get_status() );
		$this->assertSame( 200, $this->request( 'PATCH', "/tickets/{$ticket->key}", [ 'title' => 'Better title' ] )->get_status(), 'Reporters can still edit their own ticket.' );
	}

	public function test_reporters_cannot_edit_other_peoples_tickets(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( Roles::REPORTER ) );

		$this->assertSame( 403, $this->request( 'PATCH', "/tickets/{$ticket->key}", [ 'title' => 'Hijacked' ] )->get_status() );
	}

	public function test_list_filters_and_pagination_headers(): void {
		$project = $this->make_project();
		$other   = $this->make_project( 'OPS', 'Operations' );
		foreach ( [ 'high', 'high', 'high', 'low' ] as $priority ) {
			$this->make_ticket( $project, [ 'priority' => $priority ] );
		}
		$this->make_ticket( $other, [ 'priority' => 'high' ] );
		wp_set_current_user( $this->make_user() );

		$response = $this->request(
			'GET',
			'/tickets',
			[
				'project'  => 'WEB',
				'priority' => 'high',
				'per_page' => 2,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $response->get_data() );
		$this->assertSame( '3', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', $response->get_headers()['X-WP-TotalPages'] );
	}

	public function test_unknown_ticket_is_404(): void {
		wp_set_current_user( $this->make_user() );

		$this->assertSame( 404, $this->request( 'GET', '/tickets/WEB-999' )->get_status() );
	}

	public function test_comments_are_created_listed_and_hidden_from_generic_queries(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( Roles::DEVELOPER ) );

		$created = $this->request( 'POST', "/tickets/{$ticket->key}/comments", [ 'content' => 'On it <script>x()</script>' ] );
		$this->assertSame( 201, $created->get_status() );
		$this->assertStringNotContainsString( '<script>', $created->get_data()['content'] );

		$listed = $this->request( 'GET', "/tickets/{$ticket->key}/comments" );
		$this->assertCount( 1, $listed->get_data() );

		$this->go_to( home_url( '/' ) ); // A front-end request, like a "recent comments" widget.
		$this->assertSame( [], get_comments( [ 'post_id' => $ticket->id ] ), 'Generic queries must not see ticket comments.' );
		$this->assertCount( 1, get_comments( [ 'type' => CommentService::TYPE ] ) );
	}

	public function test_commenting_is_rate_limited(): void {
		$ticket = $this->make_ticket( $this->make_project() );
		wp_set_current_user( $this->make_user( Roles::DEVELOPER ) );

		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertSame( 201, $this->request( 'POST', "/tickets/{$ticket->key}/comments", [ 'content' => "Comment {$i}" ] )->get_status() );
		}
		$this->assertSame( 429, $this->request( 'POST', "/tickets/{$ticket->key}/comments", [ 'content' => 'One too many' ] )->get_status() );
	}

	public function test_board_groups_tickets_by_status(): void {
		$project = $this->make_project();
		$this->make_ticket( $project );
		$moving = $this->make_ticket( $project );
		$this->plugin()->tickets()->transition( $moving->id, \Ticketforge\Domain\Status::InProgress, 1 );
		wp_set_current_user( $this->make_user() );

		$columns = $this->request( 'GET', '/projects/web/board' )->get_data()['columns'];

		$this->assertSame( [ 'todo', 'in_progress', 'in_review', 'done' ], array_column( $columns, 'status' ) );
		$this->assertSame( [ 1, 1, 0, 0 ], array_column( $columns, 'total' ) );
	}

	public function test_only_managers_create_projects(): void {
		wp_set_current_user( $this->make_user( Roles::DEVELOPER ) );
		$this->assertSame(
			403,
			$this->request(
				'POST',
				'/projects',
				[
					'name' => 'Ops',
					'key'  => 'OPS',
				]
			)->get_status()
		);

		wp_set_current_user( $this->make_user( Roles::MANAGER ) );
		$response = $this->request(
			'POST',
			'/projects',
			[
				'name' => 'Ops',
				'key'  => 'ops',
			]
		);
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'OPS', $response->get_data()['key'] );
	}
}
