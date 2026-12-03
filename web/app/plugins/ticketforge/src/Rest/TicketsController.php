<?php
/**
 * /ticketforge/v1/tickets endpoints.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Domain\Exception\NotFound;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketChanges;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Domain\TicketKey;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Domain\TicketType;
use Ticketforge\Repository\ActivityRepository;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Security\RateLimiter;
use Ticketforge\Service\TicketService;
use Ticketforge\Service\WatchService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Tickets resource.
 *
 *   GET    /tickets                    list with filters + pagination headers
 *   POST   /tickets                    create
 *   GET    /tickets/WEB-12             read
 *   PATCH  /tickets/WEB-12             update some fields
 *   DELETE /tickets/WEB-12             delete
 *   POST   /tickets/WEB-12/transition  change status (workflow enforced)
 *   GET    /tickets/WEB-12/activity    history
 *   POST   /tickets/WEB-12/watch       start watching (DELETE: stop)
 */
final class TicketsController extends Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'tickets';

	/**
	 * Create the controller.
	 *
	 * @param TicketService      $service    Ticket use cases.
	 * @param TicketRepository   $tickets    Ticket storage.
	 * @param ProjectRepository  $projects   Project storage.
	 * @param ActivityRepository $activity   Activity storage.
	 * @param TicketSerializer   $serializer JSON shapes.
	 * @param RateLimiter        $limiter    Abuse protection.
	 * @param WatchService       $watching   Watchers.
	 */
	public function __construct(
		private readonly TicketService $service,
		private readonly TicketRepository $tickets,
		private readonly ProjectRepository $projects,
		private readonly ActivityRepository $activity,
		private readonly TicketSerializer $serializer,
		private readonly RateLimiter $limiter,
		private readonly WatchService $watching,
	) {
	}

	/**
	 * Register routes. Runs on `rest_api_init`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_items' ],
					'permission_callback' => [ $this, 'get_items_permissions_check' ],
					'args'                => $this->get_collection_params(),
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_item' ],
					'permission_callback' => [ $this, 'create_item_permissions_check' ],
					'args'                => $this->ticket_args( true ),
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/' . self::key_pattern(),
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_item' ],
					'permission_callback' => [ $this, 'get_item_permissions_check' ],
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update_item' ],
					'permission_callback' => [ $this, 'update_item_permissions_check' ],
					'args'                => $this->ticket_args( false ),
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_item' ],
					'permission_callback' => [ $this, 'delete_item_permissions_check' ],
				],
				'schema' => [ $this, 'get_public_item_schema' ],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/' . self::key_pattern() . '/transition',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'transition' ],
				'permission_callback' => [ $this, 'transition_permissions_check' ],
				'args'                => [
					'status' => [
						'description' => __( 'Target status.', 'ticketforge' ),
						'type'        => 'string',
						'enum'        => array_column( Status::cases(), 'value' ),
						'required'    => true,
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/' . self::key_pattern() . '/activity',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_activity' ],
				'permission_callback' => [ $this, 'get_item_permissions_check' ],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . $this->rest_base . '/' . self::key_pattern() . '/watch',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'watch' ],
					'permission_callback' => [ $this, 'get_item_permissions_check' ],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'watch' ],
					'permission_callback' => [ $this, 'get_item_permissions_check' ],
				],
			]
		);
	}

	/*
	 * -------------------------------------------------------------------------
	 * Permission callbacks: run BEFORE the handler. Never return true by default.
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Who may list tickets.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items_permissions_check( $request ): bool|WP_Error {
		return current_user_can( Capabilities::VIEW ) ? true : $this->forbidden();
	}

	/**
	 * Who may read one ticket.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_item_permissions_check( $request ): bool|WP_Error {
		return current_user_can( Capabilities::VIEW ) ? true : $this->forbidden();
	}

	/**
	 * Who may create tickets.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item_permissions_check( $request ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::TICKET_CAPS['create'] ) ) {
			return $this->forbidden();
		}
		if ( ! $this->limiter->attempt( 'create_ticket', 'user:' . get_current_user_id(), 20, MINUTE_IN_SECONDS ) ) {
			return $this->rate_limited();
		}
		return true;
	}

	/**
	 * Who may update this ticket.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update_item_permissions_check( $request ): bool|WP_Error {
		$ticket = $this->find( $request );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		if ( ! current_user_can( 'edit_post', $ticket->id ) ) {
			return $this->forbidden();
		}
		if ( $request->has_param( 'assignee_id' ) && ! current_user_can( Capabilities::ASSIGN, $ticket->id ) ) {
			return $this->forbidden( __( 'You are not allowed to assign tickets.', 'ticketforge' ) );
		}
		return true;
	}

	/**
	 * Who may delete this ticket.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delete_item_permissions_check( $request ): bool|WP_Error {
		$ticket = $this->find( $request );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return current_user_can( 'delete_post', $ticket->id ) ? true : $this->forbidden();
	}

	/**
	 * Who may move this ticket.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function transition_permissions_check( WP_REST_Request $request ): bool|WP_Error {
		$ticket = $this->find( $request );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return current_user_can( Capabilities::TRANSITION, $ticket->id ) ? true : $this->forbidden();
	}

	/*
	 * -------------------------------------------------------------------------
	 * Handlers.
	 * -------------------------------------------------------------------------
	 */

	/**
	 * GET /tickets
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$page = $this->tickets->query( $this->query_from_request( $request ) );

				$response = new WP_REST_Response( array_map( [ $this->serializer, 'ticket' ], $page->items ) );
				$response->header( 'X-WP-Total', (string) $page->total );
				$response->header( 'X-WP-TotalPages', (string) $page->total_pages() );
				return $response;
			}
		);
	}

	/**
	 * GET /tickets/KEY
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_item( $request ): WP_REST_Response|WP_Error {
		$ticket = $this->find( $request );
		return $ticket instanceof WP_Error ? $ticket : new WP_REST_Response( $this->serializer->ticket( $ticket ) );
	}

	/**
	 * POST /tickets
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$project = $this->projects->find_by_key( (string) $request['project'] )
					?? throw ValidationFailed::field( 'project', __( 'Unknown project.', 'ticketforge' ) );

				$input = $this->input( $request ) + [ 'project_id' => $project->id ];
				if ( isset( $input['assignee_id'] ) && ! current_user_can( Capabilities::ASSIGN_ANY ) ) {
					unset( $input['assignee_id'] );
				}

				$ticket   = $this->service->create( TicketDraft::from_array( $input ), get_current_user_id() );
				$response = new WP_REST_Response( $this->serializer->ticket( $ticket ), 201 );
				$response->header( 'Location', rest_url( sprintf( '%s/%s/%s', $this->namespace, $this->rest_base, $ticket->key ) ) );
				return $response;
			}
		);
	}

	/**
	 * PATCH /tickets/KEY
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update_item( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$ticket  = $this->service->get_by_key( TicketKey::parse( (string) $request['key'] ) );
				$updated = $this->service->update( $ticket->id, TicketChanges::from_array( $this->input( $request ) ), get_current_user_id() );
				return new WP_REST_Response( $this->serializer->ticket( $updated ) );
			}
		);
	}

	/**
	 * DELETE /tickets/KEY
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delete_item( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$ticket = $this->service->get_by_key( TicketKey::parse( (string) $request['key'] ) );
				$data   = $this->serializer->ticket( $ticket );
				$this->service->delete( $ticket->id );
				return new WP_REST_Response(
					[
						'deleted'  => true,
						'previous' => $data,
					]
				);
			}
		);
	}

	/**
	 * POST /tickets/KEY/transition
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function transition( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$ticket  = $this->service->get_by_key( TicketKey::parse( (string) $request['key'] ) );
				$updated = $this->service->transition( $ticket->id, Status::from( (string) $request['status'] ), get_current_user_id() );
				return new WP_REST_Response( $this->serializer->ticket( $updated ) );
			}
		);
	}

	/**
	 * GET /tickets/KEY/activity
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_activity( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$ticket = $this->find( $request );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		return new WP_REST_Response( array_map( [ $this->serializer, 'activity' ], $this->activity->for_ticket( $ticket->id, 100 ) ) );
	}

	/**
	 * POST/DELETE /tickets/KEY/watch
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function watch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$ticket = $this->find( $request );
		if ( $ticket instanceof WP_Error ) {
			return $ticket;
		}
		$user = get_current_user_id();
		$want = 'DELETE' !== $request->get_method();
		if ( $this->watching->is_watching( $ticket->id, $user ) !== $want ) {
			$this->watching->toggle( $ticket->id, $user );
		}
		return new WP_REST_Response(
			[
				'watching' => $want,
				'watchers' => count( $this->watching->watchers( $ticket->id ) ),
			]
		);
	}

	/*
	 * -------------------------------------------------------------------------
	 * Helpers.
	 * -------------------------------------------------------------------------
	 */

	/**
	 * Load the ticket named in the URL, or a 404 error.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function find( WP_REST_Request $request ): Ticket|WP_Error {
		$key = TicketKey::try_parse( (string) $request['key'] );
		if ( null === $key ) {
			return new WP_Error( 'tf_not_found', __( 'Ticket not found.', 'ticketforge' ), [ 'status' => 404 ] );
		}
		try {
			return $this->service->get_by_key( $key );
		} catch ( NotFound $e ) {
			return new WP_Error( 'tf_not_found', $e->getMessage(), [ 'status' => 404 ] );
		}
	}

	/**
	 * Ticket fields sent in the request body (only those present).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function input( WP_REST_Request $request ): array {
		$input = [];
		foreach ( [ 'title', 'description', 'type', 'priority', 'assignee_id', 'points', 'due_date', 'labels' ] as $field ) {
			if ( $request->has_param( $field ) ) {
				$input[ $field ] = $request->get_param( $field );
			}
		}
		if ( $request->has_param( 'parent' ) ) {
			$parent_key         = TicketKey::try_parse( (string) $request->get_param( 'parent' ) );
			$parent             = null === $parent_key ? null : $this->service->get_by_key( $parent_key );
			$input['parent_id'] = $parent?->id;
		}
		return $input;
	}

	/**
	 * Translate query-string filters into a TicketQuery.
	 *
	 * @param WP_REST_Request $request Request.
	 * @throws ValidationFailed For an unknown project or label.
	 */
	private function query_from_request( WP_REST_Request $request ): TicketQuery {
		$project_id = null;
		if ( '' !== (string) $request['project'] ) {
			$project_id = ( $this->projects->find_by_key( (string) $request['project'] ) ?? throw ValidationFailed::field( 'project', __( 'Unknown project.', 'ticketforge' ) ) )->id;
		}

		$label_id = null;
		if ( '' !== (string) $request['label'] ) {
			$term     = get_term_by( 'slug', sanitize_title( (string) $request['label'] ), 'tf_label' );
			$label_id = $term instanceof \WP_Term ? $term->term_id : -1;
		}

		$assignee = (string) $request['assignee'];

		return new TicketQuery(
			project_id: $project_id,
			statuses: array_values( array_map( static fn ( string $s ): Status => Status::from( $s ), (array) $request['status'] ) ),
			types: array_values( array_map( static fn ( string $t ): TicketType => TicketType::from( $t ), (array) $request['type'] ) ),
			priorities: array_values( array_map( static fn ( string $p ): Priority => Priority::from( $p ), (array) $request['priority'] ) ),
			assignee_id: match ( true ) {
				'me' === $assignee     => get_current_user_id(),
				ctype_digit( $assignee ) => (int) $assignee,
				default                => null,
			},
			unassigned: 'none' === $assignee,
			label_id: $label_id,
			search: (string) $request['search'],
			open_only: (bool) $request['open'],
			order_by: (string) $request['orderby'],
			descending: 'asc' !== $request['order'],
			page: (int) $request['page'],
			per_page: (int) $request['per_page'],
		);
	}

	/**
	 * Query-string parameters for GET /tickets. WordPress validates them against these
	 * schemas before our handler runs: wrong types never reach our code.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params(): array {
		$list = static fn ( array $values, string $description ): array => [
			'description' => $description,
			'type'        => 'array',
			'items'       => [
				'type' => 'string',
				'enum' => $values,
			],
			'default'     => [],
		];

		return [
			'page'     => [
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			],
			'per_page' => [
				'type'    => 'integer',
				'default' => 25,
				'minimum' => 1,
				'maximum' => TicketQuery::MAX_PER_PAGE,
			],
			'project'  => [
				'description' => __( 'Project key, e.g. WEB.', 'ticketforge' ),
				'type'        => 'string',
				'default'     => '',
			],
			'status'   => $list( array_column( Status::cases(), 'value' ), __( 'Statuses (comma-separated or array).', 'ticketforge' ) ),
			'type'     => $list( array_column( TicketType::cases(), 'value' ), __( 'Ticket types.', 'ticketforge' ) ),
			'priority' => $list( array_column( Priority::cases(), 'value' ), __( 'Priorities.', 'ticketforge' ) ),
			'assignee' => [
				'description' => __( 'User ID, "me" or "none".', 'ticketforge' ),
				'type'        => 'string',
				'default'     => '',
				'pattern'     => '^(me|none|[0-9]*)$',
			],
			'label'    => [
				'type'    => 'string',
				'default' => '',
			],
			'search'   => [
				'type'      => 'string',
				'default'   => '',
				'maxLength' => 200,
			],
			'open'     => [
				'description' => __( 'Only tickets that are not done.', 'ticketforge' ),
				'type'        => 'boolean',
				'default'     => false,
			],
			'orderby'  => [
				'type'    => 'string',
				'enum'    => TicketQuery::ORDER_BY,
				'default' => 'priority',
			],
			'order'    => [
				'type'    => 'string',
				'enum'    => [ 'asc', 'desc' ],
				'default' => 'desc',
			],
		];
	}

	/**
	 * Body parameters for create/update. Detailed validation happens in TicketDraft and
	 * TicketChanges; here we only declare types so obviously wrong input is rejected early.
	 *
	 * @param bool $creating Whether this is POST /tickets.
	 * @return array<string, array<string, mixed>>
	 */
	private function ticket_args( bool $creating ): array {
		$args = [
			'title'       => [
				'type'      => 'string',
				'maxLength' => 200,
			],
			'description' => [ 'type' => 'string' ],
			'type'        => [
				'type' => 'string',
				'enum' => array_column( TicketType::cases(), 'value' ),
			],
			'priority'    => [
				'type' => 'string',
				'enum' => array_column( Priority::cases(), 'value' ),
			],
			'assignee_id' => [ 'type' => [ 'integer', 'null' ] ],
			'parent'      => [ 'type' => [ 'string', 'null' ] ],
			'points'      => [
				'type'    => [ 'integer', 'null' ],
				'minimum' => 0,
				'maximum' => 100,
			],
			'due_date'    => [
				'type'   => [ 'string', 'null' ],
				'format' => 'date',
			],
			'labels'      => [
				'type'  => 'array',
				'items' => [ 'type' => 'string' ],
			],
		];

		if ( $creating ) {
			$args['project']           = [
				'type'     => 'string',
				'required' => true,
			];
			$args['title']['required'] = true;
		}

		return $args;
	}

	/**
	 * JSON schema of a ticket (served at OPTIONS /tickets and used for `_fields`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$string   = [ 'type' => 'string' ];
		$nullable = static fn ( string $type ): array => [ 'type' => [ $type, 'null' ] ];
		$user     = [
			'type'       => [ 'object', 'null' ],
			'properties' => [
				'id'   => [ 'type' => 'integer' ],
				'name' => [ 'type' => 'string' ],
			],
		];

		$this->schema = [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'ticket',
			'type'       => 'object',
			'properties' => [
				'id'                  => [
					'type'     => 'integer',
					'readonly' => true,
				],
				'key'                 => $string + [ 'readonly' => true ],
				'title'               => $string,
				'description'         => $string,
				'type'                => $string + [ 'enum' => array_column( TicketType::cases(), 'value' ) ],
				'status'              => $string + [
					'enum'     => array_column( Status::cases(), 'value' ),
					'readonly' => true,
				],
				'priority'            => $string + [ 'enum' => array_column( Priority::cases(), 'value' ) ],
				'project'             => [
					'type'     => [ 'object', 'null' ],
					'readonly' => true,
				],
				'assignee'            => $user,
				'reporter'            => $user,
				'parent'              => $nullable( 'string' ),
				'points'              => $nullable( 'integer' ),
				'due_date'            => $nullable( 'string' ) + [ 'format' => 'date' ],
				'labels'              => [
					'type'  => 'array',
					'items' => $string,
				],
				'created_at'          => $string + [ 'format' => 'date-time' ],
				'updated_at'          => $string + [ 'format' => 'date-time' ],
				'url'                 => $string + [ 'format' => 'uri' ],
				'allowed_transitions' => [
					'type'  => 'array',
					'items' => $string,
				],
				'watching'            => [
					'type'     => 'boolean',
					'readonly' => true,
				],
				'can'                 => [ 'type' => 'object' ],
			],
		];

		return $this->add_additional_fields_schema( $this->schema );
	}
}
