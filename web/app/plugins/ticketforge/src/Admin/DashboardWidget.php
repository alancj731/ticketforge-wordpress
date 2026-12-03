<?php
/**
 * Dashboard widget.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;

/**
 * "My open tickets" on the wp-admin dashboard.
 */
final class DashboardWidget implements Hookable {

	/**
	 * Create the widget.
	 *
	 * @param TicketRepository $tickets Ticket storage.
	 */
	public function __construct( private readonly TicketRepository $tickets ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_dashboard_setup', [ $this, 'add' ] );
	}

	/**
	 * Register the widget for users who can see tickets.
	 */
	public function add(): void {
		if ( current_user_can( Capabilities::VIEW ) ) {
			wp_add_dashboard_widget( 'ticketforge_my_tickets', __( 'My open tickets', 'ticketforge' ), [ $this, 'render' ] );
		}
	}

	/**
	 * Print the widget.
	 */
	public function render(): void {
		$mine = $this->tickets->query(
			new TicketQuery( assignee_id: get_current_user_id(), open_only: true, order_by: 'priority', per_page: 8 )
		);

		if ( [] === $mine->items ) {
			echo '<p>' . esc_html__( 'Nothing assigned to you. Enjoy the calm!', 'ticketforge' ) . '</p>';
		} else {
			echo '<ul class="tf-widget__list">';
			foreach ( $mine->items as $ticket ) {
				printf(
					'<li><a href="%s"><strong>%s</strong></a> %s <span class="tf-badge tf-badge--%s">%s</span></li>',
					esc_url( (string) get_edit_post_link( $ticket->id ) ),
					esc_html( (string) $ticket->key ),
					esc_html( $ticket->title ),
					esc_attr( $ticket->status->value ),
					esc_html( $ticket->status->label() )
				);
			}
			echo '</ul>';
			if ( $mine->total > count( $mine->items ) ) {
				/* translators: %d: number of additional tickets. */
				echo '<p>' . esc_html( sprintf( _n( '…and %d more.', '…and %d more.', $mine->total - count( $mine->items ), 'ticketforge' ), $mine->total - count( $mine->items ) ) ) . '</p>';
			}
		}

		echo '<div class="tf-widget__counts">';
		foreach ( $this->tickets->count_by_status() as $status => $count ) {
			$label = Status::from( $status )->label();
			printf( '<span class="tf-badge tf-badge--%s">%s: %d</span>', esc_attr( $status ), esc_html( $label ), (int) $count );
		}
		echo '</div>';
	}
}
