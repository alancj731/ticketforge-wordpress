<?php
/**
 * Activity → sentence.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Rest;

use Ticketforge\Domain\ActivityEntry;
use Ticketforge\Domain\Priority;
use Ticketforge\Domain\Status;
use Ticketforge\Domain\TicketType;
use Ticketforge\Service\UserDirectory;

/**
 * "Sam changed priority from Low to High": the activity log stores raw values
 * (IDs, enum values) and this class makes them readable at display time.
 */
final class ActivityFormatter {

	/**
	 * One-line summary (without the actor's name).
	 *
	 * @param ActivityEntry $entry Entry.
	 * @param UserDirectory $users User names.
	 */
	public static function summary( ActivityEntry $entry, UserDirectory $users ): string {
		return match ( $entry->action ) {
			ActivityEntry::CREATED      => __( 'created the ticket', 'ticketforge' ),
			ActivityEntry::COMMENTED    => __( 'commented', 'ticketforge' ),
			ActivityEntry::TRANSITIONED => sprintf(
				/* translators: 1: old status, 2: new status. */
				__( 'moved the ticket from %1$s to %2$s', 'ticketforge' ),
				self::value( 'status', $entry->old_value, $users ),
				self::value( 'status', $entry->new_value, $users )
			),
			default                     => self::change( $entry, $users ),
		};
	}

	/**
	 * Summary for a field update.
	 *
	 * @param ActivityEntry $entry Entry.
	 * @param UserDirectory $users User names.
	 */
	private static function change( ActivityEntry $entry, UserDirectory $users ): string {
		$field = (string) $entry->field;
		$label = self::field_label( $field );

		if ( 'description' === $field ) {
			return __( 'updated the description', 'ticketforge' );
		}
		if ( null === $entry->new_value || '' === $entry->new_value ) {
			/* translators: %s: field name. */
			return sprintf( __( 'cleared %s', 'ticketforge' ), $label );
		}
		if ( null === $entry->old_value || '' === $entry->old_value ) {
			/* translators: 1: field name, 2: new value. */
			return sprintf( __( 'set %1$s to %2$s', 'ticketforge' ), $label, self::value( $field, $entry->new_value, $users ) );
		}
		return sprintf(
			/* translators: 1: field name, 2: old value, 3: new value. */
			__( 'changed %1$s from %2$s to %3$s', 'ticketforge' ),
			$label,
			self::value( $field, $entry->old_value, $users ),
			self::value( $field, $entry->new_value, $users )
		);
	}

	/**
	 * Translated field name.
	 *
	 * @param string $field Field.
	 */
	private static function field_label( string $field ): string {
		return match ( $field ) {
			'title'       => __( 'the title', 'ticketforge' ),
			'type'        => __( 'the type', 'ticketforge' ),
			'priority'    => __( 'the priority', 'ticketforge' ),
			'assignee_id' => __( 'the assignee', 'ticketforge' ),
			'parent_id'   => __( 'the epic', 'ticketforge' ),
			'points'      => __( 'the story points', 'ticketforge' ),
			'due_date'    => __( 'the due date', 'ticketforge' ),
			'labels'      => __( 'the labels', 'ticketforge' ),
			default       => $field,
		};
	}

	/**
	 * Human-readable value.
	 *
	 * @param string        $field Field.
	 * @param string|null   $value Raw value.
	 * @param UserDirectory $users User names.
	 */
	private static function value( string $field, ?string $value, UserDirectory $users ): string {
		$value = (string) $value;
		return match ( $field ) {
			'status'      => Status::tryFrom( $value )?->label() ?? $value,
			'priority'    => Priority::tryFrom( $value )?->label() ?? $value,
			'type'        => TicketType::tryFrom( $value )?->label() ?? $value,
			'assignee_id' => $users->name( (int) $value ),
			'parent_id'   => '#' . $value,
			default       => $value,
		};
	}
}
