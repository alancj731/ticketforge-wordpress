<?php
/**
 * /ticketforge/v1/tickets/KEY/comments endpoints.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Domain\TicketKey;
use Ticketforge\Security\Capabilities;
use Ticketforge\Security\RateLimiter;
use Ticketforge\Service\CommentService;
use Ticketforge\Service\TicketService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Comments on a ticket.
 *
 *   GET  /tickets/WEB-12/comments
 *   POST /tickets/WEB-12/comments   { "content": "…" }
 */
final class CommentsController extends Controller {

	/**
	 * Create the controller.
	 *
	 * @param TicketService    $tickets    Ticket use cases.
	 * @param CommentService   $comments   Comment use cases.
	 * @param TicketSerializer $serializer JSON shapes.
	 * @param RateLimiter      $limiter    Abuse protection.
	 */
	public function __construct(
		private readonly TicketService $tickets,
		private readonly CommentService $comments,
		private readonly TicketSerializer $serializer,
		private readonly RateLimiter $limiter,
	) {
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tickets/' . self::key_pattern() . '/comments',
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
						'content' => [
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
							'maxLength' => CommentService::MAX_LENGTH,
						],
					],
				],
			]
		);
	}

	/**
	 * Who may read comments.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items_permissions_check( $request ): bool|WP_Error {
		return current_user_can( Capabilities::VIEW ) ? true : $this->forbidden();
	}

	/**
	 * Who may comment: checked against this specific ticket (meta capability).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item_permissions_check( $request ): bool|WP_Error {
		$key = TicketKey::try_parse( (string) $request['key'] );
		$id  = null === $key ? null : $this->tickets_id( $key );
		if ( null === $id ) {
			return new WP_Error( 'tf_not_found', __( 'Ticket not found.', 'ticketforge' ), [ 'status' => 404 ] );
		}
		if ( ! current_user_can( Capabilities::COMMENT, $id ) ) {
			return $this->forbidden();
		}
		if ( ! $this->limiter->attempt( 'comment', 'user:' . get_current_user_id(), 10, MINUTE_IN_SECONDS ) ) {
			return $this->rate_limited();
		}
		return true;
	}

	/**
	 * GET comments.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get_items( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$ticket = $this->tickets->get_by_key( TicketKey::parse( (string) $request['key'] ) );
				return new WP_REST_Response( array_map( [ $this->serializer, 'comment' ], $this->comments->for_ticket( $ticket->id ) ) );
			}
		);
	}

	/**
	 * POST a comment.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create_item( $request ): WP_REST_Response|WP_Error {
		return $this->respond(
			function () use ( $request ): WP_REST_Response {
				$ticket  = $this->tickets->get_by_key( TicketKey::parse( (string) $request['key'] ) );
				$comment = $this->comments->add( $ticket, (string) $request['content'], get_current_user_id() );
				return new WP_REST_Response( $this->serializer->comment( $comment ), 201 );
			}
		);
	}

	/**
	 * Post ID for a key, or null.
	 *
	 * @param TicketKey $key Key.
	 */
	private function tickets_id( TicketKey $key ): ?int {
		try {
			return $this->tickets->get_by_key( $key )->id;
		} catch ( \Ticketforge\Domain\Exception\NotFound ) {
			return null;
		}
	}
}
