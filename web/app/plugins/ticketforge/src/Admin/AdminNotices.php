<?php
/**
 * Flash messages for wp-admin.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;

/**
 * Shows an error on the page *after* a redirect.
 *
 * Saves in wp-admin follow the Post/Redirect/Get pattern: the form POSTs, WordPress saves and
 * redirects, the browser GETs the edit screen again. Anything we want to tell the user must
 * survive that redirect, so we park it in a short-lived, per-user transient.
 */
final class AdminNotices implements Hookable {

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	/**
	 * Queue error messages for the current user.
	 *
	 * @param array<string, string>|list<string> $messages Messages (keys are ignored).
	 */
	public function errors( array $messages ): void {
		$key      = $this->key();
		$existing = get_transient( $key );
		$existing = is_array( $existing ) ? $existing : [];
		set_transient( $key, array_merge( $existing, array_values( $messages ) ), MINUTE_IN_SECONDS );
	}

	/**
	 * Print and forget queued messages.
	 */
	public function render(): void {
		$messages = get_transient( $this->key() );
		if ( ! is_array( $messages ) || [] === $messages ) {
			return;
		}
		delete_transient( $this->key() );

		echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__( 'Ticketforge:', 'ticketforge' ) . '</strong></p><ul>';
		foreach ( $messages as $message ) {
			echo '<li>' . esc_html( (string) $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Transient name for the current user.
	 */
	private function key(): string {
		return 'ticketforge_notices_' . get_current_user_id();
	}
}
