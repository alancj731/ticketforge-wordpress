<?php
/**
 * /ticketforge/v1/projects endpoints.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Domain\Exception\NotFound;
use Ticketforge\Domain\Project;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Projects and their boards.
 *
 *   GET  /projects
 *   POST /projects              { "name": "Website", "key": "WEB" }
 *   GET  /projects/WEB
 *   GET  /projects/WEB/board    tickets grouped by status column
 */
final class ProjectsController extends Controller {

	/**
	 * How many cards each board column shows.
	 */
	public const BOARD_COLUMN_LIMIT = 50;

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'projects';

	/**
	 * Create the controller.
	 *
	 * @param ProjectRepository $projects   Projects.
	 * @param TicketRepository  $tickets    Tickets.
	 * @param TicketSerializer  $serializer JSON shapes.
	 */
	public function __construct(
		private readonly ProjectRepository $projects,
		private readonly TicketRepository $tickets,
		private readonly TicketSerializer $serializer,
	) {
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$key = '(?P<project>[A-Za-z][A-Za-z0-9]{1,9})';

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'get_items_permissions_check' ],
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'permission_callback' => [ $this, 'create_item_permissions_check' ],
					'args'                => [
						'name'        => [
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 100,
						],
						'key'         => [
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[A-Za-z][A-Za-z0-9]{1,9}$',
						],
						'description' => [
							'type'    => 'string',
							'default' => '',
						],
						'lead_id'     => [
							'type'    => 'integer',
							'default' => 0,
						],
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/' . $key,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_item' ],
				'permission_callback' => [ $this, 'get_item_permissions_check' ],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/' . $key . '/board',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'board' ],
				'permission_callback' => [ $this, 'get_item_permissions_check' ],
				'args'                => [
					'assignee' => [
						'type'    => 'string',
						'default' => '',
						'pattern' => '^(me|[0-9]*)$',
					],
				],
			]
		);
	}

	/**
	 * Who may list projects.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items_permissions_check( $request ): bool|WP_Error {
		return current_user_can( Capabilities::VIEW ) ? true : $this->forbidden();
	}

	/**
	 * Who may read a project.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_item_permissions_check( $request ): bool|WP_Error {
		return current_user_can( Capabilities::VIEW ) ? true : $this->forbidden();
	}

	/**
	 * Who may create projects.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item_permissions_check( $request ): bool|WP_Error {
		return current_user_can( Capabilities::MANAGE_PROJECTS ) ? true : $this->forbidden();
	}

	/**
	 * GET /projects
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items( $request ): WP_REST_Response {
		return new WP_REST_Response( array_map( [ $this, 'project' ], $this->projects->all() ) );
	}

	/**
	 * GET /projects/KEY
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_item( $request ): WP_REST_Response|WP_Error {
		return $this->respond( fn (): WP_REST_Response => new WP_REST_Response( $this->project( $this->find( $request ) ) ) );
	}

	/**
	 * POST /projects
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$project = $this->projects->create(
					sanitize_text_field( (string) $request['name'] ),
					strtoupper( (string) $request['key'] ),
					sanitize_textarea_field( (string) $request['description'] ),
					(int) $request['lead_id']
				);
				return new WP_REST_Response( $this->project( $project ), 201 );
			}
		);
	}

	/**
	 * GET /projects/KEY/board: one column per status, cards ordered by priority.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function board( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$project  = $this->find( $request );
				$assignee = (string) $request['assignee'];
				$columns  = [];

				foreach ( Status::ordered() as $status ) {
					$page = $this->tickets->query(
						new TicketQuery(
							project_id: $project->id,
							statuses: [ $status ],
							assignee_id: match ( $assignee ) {
								''      => null,
								'me'    => get_current_user_id(),
								default => (int) $assignee,
							},
							order_by: 'priority',
							per_page: self::BOARD_COLUMN_LIMIT,
						)
					);
					$columns[] = [
						'status'  => $status->value,
						'label'   => $status->label(),
						'total'   => $page->total,
						'tickets' => array_map( [ $this->serializer, 'ticket' ], $page->items ),
					];
				}

				return new WP_REST_Response(
					[
						'project' => $this->project( $project ),
						'columns' => $columns,
					]
				);
			}
		);
	}

	/**
	 * Serialize a project.
	 *
	 * @param Project $project Project.
	 * @return array<string, mixed>
	 */
	public function project( Project $project ): array {
		return [
			'id'           => $project->id,
			'key'          => $project->key,
			'name'         => $project->name,
			'description'  => $project->description,
			'lead'         => $this->serializer->user( $project->lead_id ),
			'ticket_count' => $project->ticket_count,
			'url'          => home_url( '/projects/' . $project->slug . '/' ),
		];
	}

	/**
	 * Load the project named in the URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @throws NotFound When there is no such project.
	 */
	private function find( WP_REST_Request $request ): Project {
		$key = strtoupper( (string) $request['project'] );
		return $this->projects->find_by_key( $key ) ?? throw NotFound::project( $key );
	}
}
