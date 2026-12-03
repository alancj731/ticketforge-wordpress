<?php
/**
 * Ticket comments.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Service;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\ActivityEntry;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\Ticket;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\ActivityRepository;
use Ticketforge\Security\Capabilities;
use WP_Comment;
use WP_Comment_Query;

/**
 * Comments on tickets are regular WordPress comments with their own type, `tf_comment`.
 *
 * The custom type keeps them out of public places that list comments (recent-comments
 * widgets, comment feeds) and lets us query them precisely.
 */
final class CommentService implements Hookable {

	public const TYPE       = 'tf_comment';
	public const MAX_LENGTH = 10000;

	/**
	 * Create the service.
	 *
	 * @param ActivityRepository $activity Activity log.
	 */
	public function __construct( private readonly ActivityRepository $activity ) {
	}

	/**
	 * Attach privacy hooks.
	 */
	public function register_hooks(): void {
		add_action( 'pre_get_comments', [ $this, 'hide_from_generic_queries' ] );
		add_filter( 'comment_feed_where', [ $this, 'hide_from_feeds' ] );
		add_action( 'pre_comment_on_post', [ $this, 'guard_core_comment_form' ] );
	}

	/**
	 * Add a comment to a ticket.
	 *
	 * @param Ticket $ticket  Ticket.
	 * @param string $content Comment text (basic HTML allowed).
	 * @param int    $user_id Author.
	 * @throws ValidationFailed When the comment is empty or too long.
	 * @throws \RuntimeException When the database refuses the insert.
	 */
	public function add( Ticket $ticket, string $content, int $user_id ): WP_Comment {
		$content = trim( wp_kses_data( $content ) );
		if ( '' === $content ) {
			throw ValidationFailed::field( 'content', __( 'A comment cannot be empty.', 'ticketforge' ) );
		}
		if ( mb_strlen( $content ) > self::MAX_LENGTH ) {
			throw ValidationFailed::field( 'content', __( 'That comment is too long.', 'ticketforge' ) );
		}

		$user    = get_userdata( $user_id );
		$id      = wp_insert_comment(
			[
				'comment_post_ID'      => $ticket->id,
				'comment_content'      => $content,
				'comment_type'         => self::TYPE,
				'comment_approved'     => 1,
				'user_id'              => $user_id,
				'comment_author'       => false === $user ? '' : $user->display_name,
				'comment_author_email' => false === $user ? '' : $user->user_email,
			]
		);
		$comment = false === $id ? null : get_comment( $id );
		if ( ! $comment instanceof WP_Comment ) {
			throw new \RuntimeException( 'Could not save the comment.' );
		}

		$this->activity->log( $ticket->id, $user_id, ActivityEntry::COMMENTED, null, null, (string) $comment->comment_ID );

		/**
		 * Fires after someone commented on a ticket.
		 *
		 * @param Ticket     $ticket  The ticket.
		 * @param WP_Comment $comment The new comment.
		 * @param int        $user_id The author.
		 */
		do_action( 'ticketforge/ticket/commented', $ticket, $comment, $user_id );

		return $comment;
	}

	/**
	 * Comments of a ticket, oldest first.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @return list<WP_Comment>
	 */
	public function for_ticket( int $ticket_id ): array {
		return array_values(
			get_comments(
				[
					'post_id' => $ticket_id,
					'type'    => self::TYPE,
					'status'  => 'approve',
					'orderby' => 'comment_date_gmt',
					'order'   => 'ASC',
					'number'  => 500,
				]
			)
		);
	}

	/**
	 * Generic comment queries (widgets, themes) never see ticket comments.
	 *
	 * @param WP_Comment_Query $query Query.
	 */
	public function hide_from_generic_queries( WP_Comment_Query $query ): void {
		if ( is_admin() || '' !== ( $query->query_vars['type'] ?? '' ) ) {
			return;
		}
		$excluded                          = (array) ( $query->query_vars['type__not_in'] ?? [] );
		$query->query_vars['type__not_in'] = array_merge( $excluded, [ self::TYPE ] );
	}

	/**
	 * Comment RSS feeds never include ticket comments.
	 *
	 * @param string $where SQL WHERE clause.
	 */
	public function hide_from_feeds( string $where ): string {
		global $wpdb;
		return $where . $wpdb->prepare( ' AND comment_type <> %s', self::TYPE );
	}

	/**
	 * WordPress's own comment form (wp-comments-post.php) must not be a back door
	 * for commenting on tickets you can't access.
	 *
	 * @param int $post_id Post being commented on.
	 */
	public function guard_core_comment_form( int $post_id ): void {
		if ( TicketPostType::POST_TYPE === get_post_type( $post_id ) && ! current_user_can( Capabilities::COMMENT, $post_id ) ) {
			wp_die( esc_html__( 'You cannot comment on this ticket.', 'ticketforge' ), '', [ 'response' => 403 ] );
		}
	}
}
