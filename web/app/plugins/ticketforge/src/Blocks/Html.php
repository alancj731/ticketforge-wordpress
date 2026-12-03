<?php
/**
 * View helpers for block templates.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Blocks;

use DateTimeImmutable;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Project;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\Ticket;
use Ticketforge\Plugin;
use Ticketforge\PostType\ProjectTaxonomy;

/**
 * Small helpers shared by the blocks' render.php files. Every method returns escaped HTML,
 * so templates can echo the result directly.
 */
final class Html {

	/**
	 * The project a block should show: the one named in its settings, or the project
	 * whose page we are on.
	 *
	 * @param string $key Project key from the block attributes ('' = use the current page).
	 */
	public static function current_project( string $key ): ?Project {
		$projects = Plugin::instance()->projects();
		if ( '' !== $key ) {
			return $projects->find_by_key( strtoupper( $key ) );
		}
		if ( is_tax( ProjectTaxonomy::TAXONOMY ) ) {
			return $projects->find( (int) get_queried_object_id() );
		}
		return null;
	}

	/**
	 * Status badge.
	 *
	 * @param Status $status Status.
	 */
	public static function status( Status $status ): string {
		return sprintf( '<span class="tf-badge tf-badge--%s">%s</span>', esc_attr( $status->value ), esc_html( $status->label() ) );
	}

	/**
	 * Priority label with an icon-like marker.
	 *
	 * @param Priority $priority Priority.
	 */
	public static function priority( Priority $priority ): string {
		return sprintf( '<span class="tf-priority tf-priority--%s">%s</span>', esc_attr( $priority->value ), esc_html( $priority->label() ) );
	}

	/**
	 * A user's display name, or "Unassigned".
	 *
	 * @param int|null $user_id User ID.
	 */
	public static function user( ?int $user_id ): string {
		if ( null === $user_id || $user_id <= 0 ) {
			return '<span class="tf-muted">' . esc_html__( 'Unassigned', 'ticketforge' ) . '</span>';
		}
		return esc_html( Plugin::instance()->users()->name( $user_id ) );
	}

	/**
	 * A date as a <time> element, e.g. "3 hours ago" with the exact time on hover.
	 *
	 * @param DateTimeImmutable $date Date.
	 */
	public static function ago( DateTimeImmutable $date ): string {
		return sprintf(
			'<time datetime="%s" title="%s">%s</time>',
			esc_attr( $date->format( DATE_ATOM ) ),
			esc_attr( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $date->getTimestamp() ) ),
			/* translators: %s: time difference, e.g. "3 hours". */
			esc_html( sprintf( __( '%s ago', 'ticketforge' ), human_time_diff( $date->getTimestamp() ) ) )
		);
	}

	/**
	 * A calendar date.
	 *
	 * @param DateTimeImmutable $date Date.
	 */
	public static function date( DateTimeImmutable $date ): string {
		return sprintf( '<time datetime="%s">%s</time>', esc_attr( $date->format( 'Y-m-d' ) ), esc_html( (string) wp_date( (string) get_option( 'date_format' ), $date->getTimestamp() ) ) );
	}

	/**
	 * An inline notice.
	 *
	 * @param string $message Message.
	 * @param string $type    "info" or "error".
	 */
	public static function notice( string $message, string $type = 'info' ): string {
		return sprintf( '<p class="tf-notice tf-notice--%s">%s</p>', esc_attr( $type ), esc_html( $message ) );
	}

	/**
	 * A list of form errors.
	 *
	 * @param array<string, string> $errors Field => message.
	 */
	public static function errors( array $errors ): string {
		if ( [] === $errors ) {
			return '';
		}
		$items = array_map( static fn ( string $message ): string => '<li>' . esc_html( $message ) . '</li>', $errors );
		return '<div class="tf-notice tf-notice--error" role="alert"><ul>' . implode( '', $items ) . '</ul></div>';
	}

	/**
	 * Load the WP_Post objects of many tickets in one query, so permalinks, titles and
	 * capability checks for each card don't each hit the database.
	 *
	 * @param array<Ticket> $tickets Tickets.
	 */
	public static function prime_posts( array $tickets ): void {
		$ids = array_map( static fn ( Ticket $t ): int => $t->id, $tickets );
		if ( [] !== $ids ) {
			_prime_post_caches( $ids, false, false );
		}
	}
}
