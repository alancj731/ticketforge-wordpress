<?php
/**
 * Capabilities and meta-capability mapping.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Security;

use Ticketforge\Contracts\Hookable;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\TicketRepository;

/**
 * WordPress permissions have two layers:
 *
 *  - PRIMITIVE capabilities are stored on roles: "edit_tf_tickets", "tf_transition_tickets".
 *  - META capabilities describe an action on a specific object: current_user_can(
 *    'tf_transition_ticket', 42 ). The `map_meta_cap` filter translates them into the
 *    primitive capabilities the user must have, possibly depending on the object.
 *
 * Code should always ask meta capabilities. The rules then live in one place: here.
 */
final class Capabilities implements Hookable {

	// Primitive capabilities granted to roles.
	public const VIEW            = 'tf_view_tickets';
	public const TRANSITION_ANY  = 'tf_transition_tickets';
	public const ASSIGN_ANY      = 'tf_assign_tickets';
	public const MANAGE_PROJECTS = 'manage_tf_projects';
	public const MANAGE_SETTINGS = 'tf_manage_settings';

	// Meta capabilities, checked with an object ID: current_user_can( Capabilities::TRANSITION, $ticket_id ).
	public const TRANSITION = 'tf_transition_ticket';
	public const ASSIGN     = 'tf_assign_ticket';
	public const COMMENT    = 'tf_comment_ticket';

	/**
	 * Primitive capabilities generated for the tf_ticket post type
	 * (capability_type = tf_ticket/tf_tickets).
	 */
	public const TICKET_CAPS = [
		'create'           => 'create_tf_tickets',
		'edit'             => 'edit_tf_tickets',
		'edit_others'      => 'edit_others_tf_tickets',
		'edit_published'   => 'edit_published_tf_tickets',
		'edit_private'     => 'edit_private_tf_tickets',
		'publish'          => 'publish_tf_tickets',
		'read_private'     => 'read_private_tf_tickets',
		'delete'           => 'delete_tf_tickets',
		'delete_others'    => 'delete_others_tf_tickets',
		'delete_published' => 'delete_published_tf_tickets',
		'delete_private'   => 'delete_private_tf_tickets',
	];

	/**
	 * Create the module.
	 *
	 * @param TicketRepository $tickets Ticket storage, to look up assignees.
	 */
	public function __construct( private readonly TicketRepository $tickets ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'map_meta_cap', [ $this, 'map_meta_cap' ], 10, 4 );
	}

	/**
	 * Translate our meta capabilities into primitive ones.
	 *
	 * @param list<string> $caps    Primitive caps the user needs (so far).
	 * @param string       $cap     The capability being checked.
	 * @param int          $user_id The user.
	 * @param array<mixed> $args    Extra arguments, usually [ $object_id ].
	 * @return list<string>
	 */
	public function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, [ self::TRANSITION, self::ASSIGN, self::COMMENT ], true ) ) {
			return $caps;
		}

		$ticket_id = isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
		$post      = get_post( $ticket_id );
		if ( null === $post || TicketPostType::POST_TYPE !== $post->post_type ) {
			return [ 'do_not_allow' ];
		}

		return match ( $cap ) {
			// Anyone with the primitive cap may move any ticket; assignees may always move their own.
			// Check the cheap primitive cap first so a board of 200 cards doesn't run 200 lookups.
			self::TRANSITION => ! user_can( $user_id, self::TRANSITION_ANY ) && $this->is_assignee( $user_id, $ticket_id ) ? [ self::VIEW ] : [ self::TRANSITION_ANY ],
			self::ASSIGN     => [ self::ASSIGN_ANY ],
			self::COMMENT    => [ self::VIEW ],
		};
	}

	/**
	 * Whether the user is the ticket's assignee.
	 *
	 * @param int $user_id   User.
	 * @param int $ticket_id Ticket post ID.
	 */
	private function is_assignee( int $user_id, int $ticket_id ): bool {
		return $user_id > 0 && $this->tickets->find( $ticket_id )?->assignee_id === $user_id;
	}
}
