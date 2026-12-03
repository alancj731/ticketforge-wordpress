<?php
/**
 * Ticket fields meta box.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\Exception\TicketforgeException;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketChanges;
use Ticketforge\Domain\TicketDraft;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Domain\TicketType;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\ProjectRepository;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Service\TicketService;
use Ticketforge\Service\UserDirectory;
use WP_Post;

/**
 * The "Ticket fields" box on the ticket edit screen.
 *
 * Saving follows the classic WordPress checklist:
 *   1. ignore autosaves and revisions,
 *   2. verify the nonce (proves the request came from our form, not a forged one: CSRF),
 *   3. check the user's capability for THIS post,
 *   4. validate and sanitise input, never trusting $_POST,
 *   5. hand the change to the service layer.
 */
final class TicketFieldsMetaBox implements Hookable {

	private const NONCE_ACTION = 'ticketforge_save_fields';
	private const NONCE_FIELD  = 'ticketforge_fields_nonce';

	/**
	 * Create the meta box.
	 *
	 * @param TicketService     $service  Ticket use cases.
	 * @param TicketRepository  $tickets  Ticket storage.
	 * @param ProjectRepository $projects Project storage.
	 * @param UserDirectory     $users    User lookups.
	 * @param AdminNotices      $notices  Flash messages.
	 */
	public function __construct(
		private readonly TicketService $service,
		private readonly TicketRepository $tickets,
		private readonly ProjectRepository $projects,
		private readonly UserDirectory $users,
		private readonly AdminNotices $notices,
	) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . TicketPostType::POST_TYPE, [ $this, 'add' ] );
		add_action( 'save_post_' . TicketPostType::POST_TYPE, [ $this, 'save' ], 10, 2 );
	}

	/**
	 * Register the box in the sidebar.
	 */
	public function add(): void {
		add_meta_box( 'ticketforge-fields', __( 'Ticket fields', 'ticketforge' ), [ $this, 'render' ], TicketPostType::POST_TYPE, 'side', 'high' );
	}

	/**
	 * Print the form fields.
	 *
	 * @param WP_Post $post The ticket post.
	 */
	public function render( WP_Post $post ): void {
		$ticket = $this->tickets->find( $post->ID );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<div class="tf-fields">';

		if ( null !== $ticket ) {
			printf(
				'<p class="tf-fields__key"><strong>%s</strong> · <a href="%s">%s</a></p>',
				esc_html( (string) $ticket->key ),
				esc_url( (string) get_permalink( $post ) ),
				esc_html__( 'View in workspace', 'ticketforge' )
			);
		}

		$this->render_project( $ticket );

		if ( null !== $ticket ) {
			$this->render_status( $ticket );
		}

		$this->select( 'type', __( 'Type', 'ticketforge' ), TicketType::options(), $ticket?->type->value ?? TicketType::Task->value );
		$this->select( 'priority', __( 'Priority', 'ticketforge' ), Priority::options(), $ticket?->priority->value ?? Priority::Medium->value );

		$can_assign = null === $ticket || current_user_can( Capabilities::ASSIGN, $post->ID );
		$assignees  = [ '' => __( '— Unassigned —', 'ticketforge' ) ];
		foreach ( $this->users->assignable() as $user ) {
			$assignees[ (string) $user->ID ] = $user->display_name;
		}
		$this->select( 'assignee_id', __( 'Assignee', 'ticketforge' ), $assignees, (string) ( $ticket->assignee_id ?? '' ), ! $can_assign );

		if ( null !== $ticket && TicketType::Epic !== $ticket->type ) {
			$epics = [ '' => __( '— None —', 'ticketforge' ) ];
			foreach ( $this->tickets->query( new TicketQuery( project_id: $ticket->project_id, types: [ TicketType::Epic ], per_page: 100 ) )->items as $epic ) {
				$epics[ (string) $epic->id ] = $epic->key . ' ' . $epic->title;
			}
			$this->select( 'parent_id', __( 'Epic', 'ticketforge' ), $epics, (string) ( $ticket->parent_id ?? '' ) );
		}

		printf(
			'<p><label for="tf-points">%s</label><input type="number" min="0" max="100" id="tf-points" name="tf[points]" value="%s"></p>',
			esc_html__( 'Story points', 'ticketforge' ),
			esc_attr( (string) ( $ticket->points ?? '' ) )
		);
		printf(
			'<p><label for="tf-due">%s</label><input type="date" id="tf-due" name="tf[due_date]" value="%s"></p>',
			esc_html__( 'Due date', 'ticketforge' ),
			esc_attr( $ticket?->due_date?->format( 'Y-m-d' ) ?? '' )
		);
		printf(
			'<p><label for="tf-labels">%s</label><input type="text" id="tf-labels" name="tf[labels]" value="%s" placeholder="frontend, regression"></p>',
			esc_html__( 'Labels', 'ticketforge' ),
			esc_attr( implode( ', ', $ticket->labels ?? [] ) )
		);

		echo '</div>';
	}

	/**
	 * Save the fields when the post is saved.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save( int $post_id, WP_Post $post ): void {
		// 1. Autosaves and revisions carry no meta box data.
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		// 2. CSRF protection. Saves from REST, WP-CLI or our own service have no nonce: not our job.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		// 3. Authorisation for this specific post.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// 4. Raw input; validated by TicketDraft / TicketChanges below.
		$input = isset( $_POST['tf'] ) && is_array( $_POST['tf'] ) ? map_deep( wp_unslash( $_POST['tf'] ), 'sanitize_text_field' ) : [];

		try {
			if ( $this->tickets->exists( $post_id ) ) {
				$this->update( $post_id, $input );
			} else {
				$this->create( $post, $input );
			}
		} catch ( ValidationFailed $e ) {
			$this->notices->errors( $e->errors );
		} catch ( TicketforgeException $e ) {
			$this->notices->errors( [ $e->getMessage() ] );
		}
	}

	/**
	 * First save of a ticket created in wp-admin: give it a number and fields.
	 *
	 * @param WP_Post              $post  Post.
	 * @param array<string, mixed> $input Sanitised input.
	 * @throws TicketforgeException When the input is invalid (the post is kept as a draft).
	 */
	private function create( WP_Post $post, array $input ): void {
		try {
			$draft = TicketDraft::from_array(
				[
					'project_id'  => $input['project_id'] ?? null,
					'title'       => $post->post_title,
					'description' => $post->post_content,
					'type'        => $input['type'] ?? TicketType::Task->value,
					'priority'    => $input['priority'] ?? Priority::Medium->value,
					'assignee_id' => $input['assignee_id'] ?? null,
					'points'      => $input['points'] ?? null,
					'due_date'    => $input['due_date'] ?? null,
					'labels'      => $input['labels'] ?? '',
				]
			);
			$this->service->attach( $post->ID, $draft, (int) $post->post_author > 0 ? (int) $post->post_author : get_current_user_id() );
		} catch ( TicketforgeException $e ) {
			// Without a ticket row the post is not a valid ticket yet: keep it as a draft.
			global $wpdb;
			$wpdb->update( $wpdb->posts, [ 'post_status' => 'draft' ], [ 'ID' => $post->ID ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Avoids re-triggering save_post.
			clean_post_cache( $post->ID );
			throw $e;
		}
	}

	/**
	 * Later saves: apply changes and an optional status transition.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $input   Sanitised input.
	 */
	private function update( int $post_id, array $input ): void {
		$fields = array_intersect_key( $input, array_flip( [ 'type', 'priority', 'points', 'due_date', 'parent_id', 'labels' ] ) );
		if ( array_key_exists( 'assignee_id', $input ) && current_user_can( Capabilities::ASSIGN, $post_id ) ) {
			$fields['assignee_id'] = $input['assignee_id'];
		}

		$this->service->update( $post_id, TicketChanges::from_array( $fields ), get_current_user_id() );

		$status = Status::tryFrom( is_string( $input['status'] ?? null ) ? $input['status'] : '' );
		if ( null !== $status && current_user_can( Capabilities::TRANSITION, $post_id ) ) {
			$this->service->transition( $post_id, $status, get_current_user_id() );
		}
	}

	/**
	 * Project selector: editable only before the ticket has a number.
	 *
	 * @param Ticket|null $ticket Existing ticket.
	 */
	private function render_project( ?Ticket $ticket ): void {
		$options = [ '' => __( '— Choose a project —', 'ticketforge' ) ];
		foreach ( $this->projects->all() as $project ) {
			$options[ (string) $project->id ] = sprintf( '%s (%s)', $project->name, $project->key );
		}
		$selected = null !== $ticket ? (string) $ticket->project_id : ( 2 === count( $options ) ? (string) array_key_last( $options ) : '' );
		$this->select( 'project_id', __( 'Project', 'ticketforge' ), $options, $selected, null !== $ticket );
	}

	/**
	 * Status selector offering only the moves the workflow allows.
	 *
	 * @param Ticket $ticket Ticket.
	 */
	private function render_status( Ticket $ticket ): void {
		$options = [ $ticket->status->value => $ticket->status->label() ];
		foreach ( $this->service->workflow()->allowed_from( $ticket->status ) as $status ) {
			/* translators: %s: status name. */
			$options[ $status->value ] = sprintf( __( '→ %s', 'ticketforge' ), $status->label() );
		}
		$this->select( 'status', __( 'Status', 'ticketforge' ), $options, $ticket->status->value, ! current_user_can( Capabilities::TRANSITION, $ticket->id ) );
	}

	/**
	 * Print a labelled <select>.
	 *
	 * @param string                    $name     Field name inside tf[...].
	 * @param string                    $label    Label.
	 * @param array<int|string, string> $options Value => label.
	 * @param string                    $selected Selected value.
	 * @param bool                      $disabled Whether the field is read-only.
	 */
	private function select( string $name, string $label, array $options, string $selected, bool $disabled = false ): void {
		printf( '<p><label for="tf-%1$s">%2$s</label><select id="tf-%1$s" name="tf[%1$s]" %3$s>', esc_attr( $name ), esc_html( $label ), disabled( $disabled, true, false ) );
		foreach ( $options as $value => $text ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $value ), selected( (string) $value, $selected, false ), esc_html( $text ) );
		}
		echo '</select></p>';
	}
}
