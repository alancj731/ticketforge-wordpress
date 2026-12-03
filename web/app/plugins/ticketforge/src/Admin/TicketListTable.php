<?php
/**
 * Ticket list screen customisations.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Database\Tables;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\PostType\TicketPostType;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Service\UserDirectory;
use WP_Post;
use WP_Query;

/**
 * Adds Key / Status / Priority / Assignee columns, filters and sorting to
 * wp-admin → Tickets.
 *
 * Filtering and sorting by our custom-table columns is done by joining that table into
 * WP_Query's SQL with the `posts_clauses` filter: the list keeps all of WordPress's
 * features (search, bulk actions, pagination) while using our indexed columns.
 */
final class TicketListTable implements Hookable {

	/**
	 * Tickets of the current page, loaded in one query.
	 *
	 * @var array<int, Ticket>
	 */
	private array $page = [];

	/**
	 * Create the module.
	 *
	 * @param TicketRepository $tickets Ticket storage.
	 * @param Tables           $tables  Table names.
	 * @param UserDirectory    $users   User lookups.
	 */
	public function __construct(
		private readonly TicketRepository $tickets,
		private readonly Tables $tables,
		private readonly UserDirectory $users,
	) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		$type = TicketPostType::POST_TYPE;
		add_filter( "manage_{$type}_posts_columns", [ $this, 'columns' ] );
		add_action( "manage_{$type}_posts_custom_column", [ $this, 'render_column' ], 10, 2 );
		add_filter( "manage_edit-{$type}_sortable_columns", [ $this, 'sortable_columns' ] );
		add_action( 'restrict_manage_posts', [ $this, 'filters' ], 10, 1 );
		add_filter( 'posts_clauses', [ $this, 'clauses' ], 10, 2 );
		add_filter( 'the_posts', [ $this, 'preload' ], 10, 2 );
	}

	/**
	 * Column definitions.
	 *
	 * @param array<string, string> $columns Default columns.
	 * @return array<string, string>
	 */
	public function columns( array $columns ): array {
		$ordered = [];
		foreach ( $columns as $key => $label ) {
			if ( 'title' === $key ) {
				$ordered['tf_key'] = __( 'Key', 'ticketforge' );
			}
			if ( 'date' === $key ) {
				$ordered['tf_status']   = __( 'Status', 'ticketforge' );
				$ordered['tf_priority'] = __( 'Priority', 'ticketforge' );
				$ordered['tf_assignee'] = __( 'Assignee', 'ticketforge' );
				continue;
				// Ticket "publish date" isn't interesting; updated time is in the row actions.
			}
			if ( 'author' === $key ) {
				$label = __( 'Reporter', 'ticketforge' );
			}
			$ordered[ $key ] = $label;
		}
		unset( $ordered['comments'] );
		return $ordered;
	}

	/**
	 * Print one cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 */
	public function render_column( string $column, int $post_id ): void {
		$ticket = $this->page[ $post_id ] ?? null;
		if ( null === $ticket ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}

		switch ( $column ) {
			case 'tf_key':
				printf( '<a href="%s"><strong>%s</strong></a>', esc_url( (string) get_edit_post_link( $post_id ) ), esc_html( (string) $ticket->key ) );
				break;
			case 'tf_status':
				printf( '<span class="tf-badge tf-badge--%s">%s</span>', esc_attr( $ticket->status->value ), esc_html( $ticket->status->label() ) );
				break;
			case 'tf_priority':
				printf( '<span class="tf-priority--%s">%s</span>', esc_attr( $ticket->priority->value ), esc_html( $ticket->priority->label() ) );
				break;
			case 'tf_assignee':
				echo esc_html( $this->users->name( $ticket->assignee_id ) );
				break;
		}
	}

	/**
	 * Sortable columns: column => orderby query var.
	 *
	 * @param array<string, string> $columns Sortable columns.
	 * @return array<string, string>
	 */
	public function sortable_columns( array $columns ): array {
		$columns['tf_key']      = 'tf_number';
		$columns['tf_priority'] = 'tf_priority';
		$columns['tf_status']   = 'tf_status';
		return $columns;
	}

	/**
	 * Filter dropdowns above the list.
	 *
	 * @param string $post_type Current post type.
	 */
	public function filters( string $post_type ): void {
		if ( TicketPostType::POST_TYPE !== $post_type ) {
			return;
		}

		// Reading filters from the URL is safe without a nonce: it only changes what is displayed.
		$status   = isset( $_GET['tf_status'] ) ? sanitize_key( wp_unslash( $_GET['tf_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$assignee = isset( $_GET['tf_assignee'] ) ? sanitize_key( wp_unslash( $_GET['tf_assignee'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		echo '<label class="screen-reader-text" for="tf-filter-status">' . esc_html__( 'Filter by status', 'ticketforge' ) . '</label>';
		echo '<select id="tf-filter-status" name="tf_status"><option value="">' . esc_html__( 'All statuses', 'ticketforge' ) . '</option>';
		foreach ( Status::options() as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $value, $status, false ), esc_html( $label ) );
		}
		echo '</select>';

		echo '<label class="screen-reader-text" for="tf-filter-assignee">' . esc_html__( 'Filter by assignee', 'ticketforge' ) . '</label>';
		echo '<select id="tf-filter-assignee" name="tf_assignee"><option value="">' . esc_html__( 'Any assignee', 'ticketforge' ) . '</option>';
		printf( '<option value="none" %s>%s</option>', selected( 'none', $assignee, false ), esc_html__( 'Unassigned', 'ticketforge' ) );
		foreach ( $this->users->assignable() as $user ) {
			printf( '<option value="%d" %s>%s</option>', (int) $user->ID, selected( (string) $user->ID, $assignee, false ), esc_html( $user->display_name ) );
		}
		echo '</select>';
	}

	/**
	 * Join our table into the admin list query for filtering and sorting.
	 *
	 * @param array<string, string> $clauses SQL clauses (where, join, orderby...).
	 * @param WP_Query              $query   The query being run.
	 * @return array<string, string>
	 */
	public function clauses( array $clauses, WP_Query $query ): array {
		if ( ! $this->is_ticket_list( $query ) ) {
			return $clauses;
		}
		global $wpdb;

		$clauses['join'] .= $wpdb->prepare( ' LEFT JOIN %i tft ON tft.post_id = %i.ID', $this->tables->tickets, $wpdb->posts );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$status = Status::tryFrom( isset( $_GET['tf_status'] ) ? sanitize_key( wp_unslash( $_GET['tf_status'] ) ) : '' );
		if ( null !== $status ) {
			$clauses['where'] .= $wpdb->prepare( ' AND tft.status = %s', $status->value );
		}

		$assignee = isset( $_GET['tf_assignee'] ) ? sanitize_key( wp_unslash( $_GET['tf_assignee'] ) ) : '';
		// phpcs:enable
		if ( 'none' === $assignee ) {
			$clauses['where'] .= ' AND tft.assignee_id IS NULL';
		} elseif ( ctype_digit( $assignee ) ) {
			$clauses['where'] .= $wpdb->prepare( ' AND tft.assignee_id = %d', (int) $assignee );
		}

		$orderby = [
			'tf_number'   => 'tft.number',
			'tf_priority' => 'tft.priority',
			'tf_status'   => "FIELD(tft.status, 'todo', 'in_progress', 'in_review', 'done')",
		][ (string) $query->get( 'orderby' ) ] ?? null;
		if ( null !== $orderby ) {
			$clauses['orderby'] = $orderby . ( 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? ' ASC' : ' DESC' );
		}

		return $clauses;
	}

	/**
	 * Load the visible tickets in one query (instead of one query per row).
	 *
	 * @param array<WP_Post|int> $posts Posts about to be displayed.
	 * @param WP_Query           $query Query.
	 * @return array<WP_Post|int>
	 */
	public function preload( array $posts, WP_Query $query ): array {
		if ( $this->is_ticket_list( $query ) ) {
			$ids        = array_map( static fn ( WP_Post|int $p ): int => $p instanceof WP_Post ? $p->ID : $p, $posts );
			$this->page = $this->tickets->find_many( $ids );
		}
		return $posts;
	}

	/**
	 * Whether this is the main query of wp-admin → Tickets.
	 *
	 * @param WP_Query $query Query.
	 */
	private function is_ticket_list( WP_Query $query ): bool {
		return is_admin() && $query->is_main_query() && TicketPostType::POST_TYPE === $query->get( 'post_type' );
	}
}
