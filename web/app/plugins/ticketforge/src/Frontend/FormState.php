<?php
/**
 * Carries form errors across a redirect.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Frontend;

/**
 * Post/Redirect/Get for front-end forms.
 *
 * After a POST we always redirect (so "reload" never re-submits the form). When the input
 * was invalid, the errors and what the user typed are parked here for a few minutes, keyed
 * by user, and the form picks them up on the next page view.
 */
final class FormState {

	private const TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Park errors and input.
	 *
	 * @param string                $form    Form name.
	 * @param int                   $user_id User.
	 * @param array<string, string> $errors  Field => message.
	 * @param array<string, mixed>  $old     Submitted values.
	 */
	public static function put( string $form, int $user_id, array $errors, array $old ): void {
		set_transient(
			self::key( $form, $user_id ),
			[
				'errors' => $errors,
				'old'    => $old,
			],
			self::TTL
		);
	}

	/**
	 * Take (and forget) the parked state.
	 *
	 * @param string $form    Form name.
	 * @param int    $user_id User.
	 * @return array{errors: array<string, string>, old: array<string, mixed>}
	 */
	public static function pull( string $form, int $user_id ): array {
		$key   = self::key( $form, $user_id );
		$state = get_transient( $key );
		if ( false !== $state ) {
			delete_transient( $key );
		}
		$state = is_array( $state ) ? $state : [];
		return [
			'errors' => is_array( $state['errors'] ?? null ) ? $state['errors'] : [],
			'old'    => is_array( $state['old'] ?? null ) ? $state['old'] : [],
		];
	}

	/**
	 * Transient name.
	 *
	 * @param string $form    Form name.
	 * @param int    $user_id User.
	 */
	private static function key( string $form, int $user_id ): string {
		return "ticketforge_form_{$form}_{$user_id}";
	}
}
