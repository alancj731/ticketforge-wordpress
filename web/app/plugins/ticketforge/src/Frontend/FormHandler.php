<?php
/**
 * Front-end form submissions.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Frontend;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\Exception\InvalidTransition;
use Ticketforge\Domain\Exception\NotFound;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Security\RateLimiter;
use Ticketforge\Service\CommentService;
use Ticketforge\Service\TicketService;
use Ticketforge\Service\WatchService;

/**
 * Handles the create-ticket, comment and move forms, which POST to wp-admin/admin-post.php.
 *
 * The admin-post.php script is WordPress's endpoint for form submissions: it loads WordPress and
 * fires `admin_post_{action}` for logged-in users (we register no `admin_post_nopriv_`
 * handler, so anonymous submissions go nowhere).
 *
 * Every handler follows the same checklist:
 *   1. nonce          (check_admin_referer: the form came from our page, not another site)
 *   2. capability     (this user may do this, to this ticket)
 *   3. rate limit     (no flooding)
 *   4. validate + act (through the service layer, same rules as the REST API)
 *   5. redirect       (Post/Redirect/Get; errors travel in FormState)
 */
final class FormHandler implements Hookable {

	public const CREATE     = 'ticketforge_create_ticket';
	public const COMMENT    = 'ticketforge_comment';
	public const TRANSITION = 'ticketforge_transition';
	public const WATCH      = 'ticketforge_watch';

	/**
	 * Create the handler.
	 *
	 * @param TicketService     $tickets  Ticket use cases.
	 * @param CommentService    $comments Comment use cases.
	 * @param ProjectRepository $projects Projects.
	 * @param RateLimiter       $limiter  Abuse protection.
	 * @param WatchService      $watching Watchers.
	 */
	public function __construct(
		private readonly TicketService $tickets,
		private readonly CommentService $comments,
		private readonly ProjectRepository $projects,
		private readonly RateLimiter $limiter,
		private readonly WatchService $watching,
	) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_post_' . self::CREATE, [ $this, 'handle_create' ] );
		add_action( 'admin_post_' . self::COMMENT, [ $this, 'handle_comment' ] );
		add_action( 'admin_post_' . self::TRANSITION, [ $this, 'handle_transition' ] );
		add_action( 'admin_post_' . self::WATCH, [ $this, 'handle_watch' ] );
	}

	/**
	 * POST: create a ticket.
	 */
	public function handle_create(): void {
		check_admin_referer( self::CREATE );
		$this->require_cap( Capabilities::TICKET_CAPS['create'] );
		$input = $this->posted( [ 'project', 'title', 'description', 'type', 'priority', 'labels' ] );

		if ( ! $this->limiter->attempt( 'create_ticket', 'user:' . get_current_user_id(), 20, MINUTE_IN_SECONDS ) ) {
			$this->fail( 'create', [ 'form' => __( 'You are creating tickets too quickly. Please wait a minute.', 'ticketforge' ) ], $input );
		}

		try {
			$ticket = $this->create( $input, get_current_user_id() );
		} catch ( ValidationFailed $e ) {
			$this->fail( 'create', $e->errors, $input );
		}
		$this->redirect( (string) get_permalink( $ticket->id ) );
	}

	/**
	 * POST: comment on a ticket.
	 *
	 * @throws \RuntimeException If the comment cannot be stored (CommentService).
	 */
	public function handle_comment(): void {
		check_admin_referer( self::COMMENT );
		$input  = $this->posted( [ 'ticket_id', 'content' ] );
		$ticket = $this->ticket_or_die( (int) $input['ticket_id'] );
		$this->require_cap( Capabilities::COMMENT, $ticket->id );

		if ( ! $this->limiter->attempt( 'comment', 'user:' . get_current_user_id(), 10, MINUTE_IN_SECONDS ) ) {
			$this->fail( 'comment', [ 'form' => __( 'You are commenting too quickly. Please wait a minute.', 'ticketforge' ) ], $input );
		}

		try {
			// Raw (unslashed) content: CommentService runs it through wp_kses_data().
			$this->comments->add( $ticket, $this->raw( 'content' ), get_current_user_id() );
		} catch ( ValidationFailed $e ) {
			$this->fail( 'comment', $e->errors, $input );
		}
		$this->redirect( get_permalink( $ticket->id ) . '#activity' );
	}

	/**
	 * POST: move a ticket to another status.
	 */
	public function handle_transition(): void {
		check_admin_referer( self::TRANSITION );
		$input  = $this->posted( [ 'ticket_id', 'status' ] );
		$ticket = $this->ticket_or_die( (int) $input['ticket_id'] );
		$this->require_cap( Capabilities::TRANSITION, $ticket->id );

		$to = Status::tryFrom( (string) $input['status'] );
		if ( null === $to ) {
			$this->fail( 'transition', [ 'status' => __( 'Unknown status.', 'ticketforge' ) ], $input );
		}
		try {
			$this->tickets->transition( $ticket->id, $to, get_current_user_id() );
		} catch ( InvalidTransition | ValidationFailed $e ) {
			$this->fail( 'transition', [ 'status' => $e->getMessage() ], $input );
		}
		$this->redirect( (string) get_permalink( $ticket->id ) );
	}

	/**
	 * POST: watch or unwatch a ticket.
	 */
	public function handle_watch(): void {
		check_admin_referer( self::WATCH );
		$input  = $this->posted( [ 'ticket_id' ] );
		$ticket = $this->ticket_or_die( (int) $input['ticket_id'] );
		$this->require_cap( Capabilities::VIEW );

		$this->watching->toggle( $ticket->id, get_current_user_id() );
		$this->redirect( (string) get_permalink( $ticket->id ) );
	}

	/**
	 * Turn the create form's fields into a ticket. Public so tests can call it without
	 * the redirect-and-exit wrapper.
	 *
	 * @param array<string, string> $input   Sanitised form fields.
	 * @param int                   $user_id Reporter.
	 * @throws ValidationFailed When the input is invalid.
	 */
	public function create( array $input, int $user_id ): Ticket {
		$project = $this->projects->find_by_key( strtoupper( $input['project'] ?? '' ) )
			?? throw ValidationFailed::field( 'project', __( 'Choose a project.', 'ticketforge' ) );

		$labels = array_values( array_filter( array_map( 'trim', explode( ',', $input['labels'] ?? '' ) ) ) );

		return $this->tickets->create(
			TicketDraft::from_array(
				[
					'project_id'  => $project->id,
					'title'       => $input['title'] ?? '',
					'description' => $input['description'] ?? '',
					'type'        => $input['type'] ?? 'task',
					'priority'    => $input['priority'] ?? 'medium',
					'labels'      => $labels,
				]
			),
			$user_id
		);
	}

	/**
	 * Sanitised POST fields (missing ones become '').
	 *
	 * @param list<string> $names Field names.
	 * @return array<string, string>
	 */
	private function posted( array $names ): array {
		$values = [];
		foreach ( $names as $name ) {
			// Sanitised right below.
			$raw             = $this->raw( $name );
			$values[ $name ] = 'description' === $name || 'content' === $name
				? sanitize_textarea_field( $raw )
				: sanitize_text_field( $raw );
		}
		return $values;
	}

	/**
	 * A POST field without sanitising, for content that is filtered with kses later.
	 *
	 * @param string $name Field.
	 */
	private function raw( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by the caller; kses runs in CommentService.
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : '';
	}

	/**
	 * Load a ticket or stop with 404.
	 *
	 * @param int $post_id Post ID.
	 */
	private function ticket_or_die( int $post_id ): Ticket {
		try {
			return $this->tickets->get( $post_id );
		} catch ( NotFound ) {
			wp_die( esc_html__( 'Ticket not found.', 'ticketforge' ), '', [ 'response' => 404 ] );
		}
	}

	/**
	 * Stop with 403 unless the user has the capability.
	 *
	 * @param string $cap     Capability.
	 * @param int    ...$args Object IDs for meta capabilities.
	 */
	private function require_cap( string $cap, int ...$args ): void {
		if ( ! current_user_can( $cap, ...$args ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ticketforge' ), '', [ 'response' => 403 ] );
		}
	}

	/**
	 * Remember errors and go back to the form.
	 *
	 * @param string                $form   Form name.
	 * @param array<string, string> $errors Field => message.
	 * @param array<string, string> $input  Submitted values.
	 */
	private function fail( string $form, array $errors, array $input ): never {
		FormState::put( $form, get_current_user_id(), $errors, $input );
		$referer = wp_get_referer();
		$this->redirect( false !== $referer ? $referer : home_url( '/tickets/' ) );
	}

	/**
	 * Redirect within this site and stop.
	 *
	 * @param string $url Target.
	 */
	private function redirect( string $url ): never {
		wp_safe_redirect( $url, 303 );
		exit;
	}
}
