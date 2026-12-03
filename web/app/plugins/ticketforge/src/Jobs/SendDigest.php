<?php
/**
 * Daily digest.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use DateTimeImmutable;
use Ticketforge\Domain\Ticket;
use Ticketforge\Domain\TicketQuery;
use Ticketforge\Repository\TicketRepository;
use Ticketforge\Security\Capabilities;
use Ticketforge\Settings\Settings;

/**
 * Recurring job (daily): email each assignee their overdue and soon-due open tickets.
 */
final class SendDigest {

	public const HOOK     = 'ticketforge/job/digest';
	public const DUE_DAYS = 2;

	/**
	 * Create the job.
	 *
	 * @param TicketRepository $tickets Tickets.
	 * @param Mailer           $mailer  Email.
	 */
	public function __construct( private readonly TicketRepository $tickets, private readonly Mailer $mailer ) {
	}

	/**
	 * Run the job.
	 *
	 * @param DateTimeImmutable|null $today "Today" in the site's timezone (tests pass one in).
	 * @return int Emails sent.
	 */
	public function handle( ?DateTimeImmutable $today = null ): int {
		if ( ! Settings::load()->digest_enabled ) {
			return 0;
		}
		$today ??= new DateTimeImmutable( 'today', wp_timezone() );
		$cutoff = $today->modify( '+' . ( self::DUE_DAYS + 1 ) . ' days' )->format( 'Y-m-d' );

		// Group every open ticket due before the cutoff by assignee.
		$by_user = [];
		$page    = 1;
		do {
			$result = $this->tickets->query(
				new TicketQuery( open_only: true, due_before: $cutoff, order_by: 'due_date', descending: false, page: $page, per_page: TicketQuery::MAX_PER_PAGE )
			);
			foreach ( $result->items as $ticket ) {
				if ( null !== $ticket->assignee_id ) {
					$by_user[ $ticket->assignee_id ][] = $ticket;
				}
			}
			++$page;
		} while ( $page <= $result->total_pages() );

		$sent = 0;
		foreach ( $by_user as $user_id => $tickets ) {
			$user = get_userdata( $user_id );
			if ( false === $user || ! user_can( $user, Capabilities::VIEW ) ) {
				continue;
			}
			$sent += (int) $this->send( $user, $tickets, $today );
		}
		return $sent;
	}

	/**
	 * One user's digest.
	 *
	 * @param \WP_User          $user    Recipient.
	 * @param list<Ticket>      $tickets Their tickets.
	 * @param DateTimeImmutable $today   Today.
	 */
	private function send( \WP_User $user, array $tickets, DateTimeImmutable $today ): bool {
		$lines = array_map(
			static function ( Ticket $ticket ) use ( $today ): string {
				$due  = $ticket->due_date?->format( 'Y-m-d' ) ?? '';
				$flag = $ticket->is_overdue( $today ) ? ' <strong style="color:#c81e1e;">' . esc_html__( 'overdue', 'ticketforge' ) . '</strong>' : '';
				return sprintf(
					'<a href="%s">%s</a> %s · %s%s',
					esc_url( (string) get_permalink( $ticket->id ) ),
					esc_html( (string) $ticket->key ),
					esc_html( $ticket->title ),
					/* translators: %s: date. */
					esc_html( sprintf( __( 'due %s', 'ticketforge' ), $due ) ),
					$flag
				);
			},
			$tickets
		);

		return $this->mailer->send(
			$user->user_email,
			/* translators: %d: number of tickets. */
			sprintf( _n( 'Your daily digest: %d ticket needs attention', 'Your daily digest: %d tickets need attention', count( $tickets ), 'ticketforge' ), count( $tickets ) ),
			__( 'Due soon or overdue', 'ticketforge' ),
			$lines,
			add_query_arg(
				[
					'assignee' => 'me',
					'sort'     => 'due_date',
				],
				home_url( '/tickets/' )
			),
			__( 'See my tickets', 'ticketforge' )
		);
	}
}
