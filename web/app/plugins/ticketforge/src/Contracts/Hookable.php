<?php
/**
 * Hookable contract.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Contracts;

/**
 * Anything that plugs into WordPress through actions and filters.
 *
 * Keeping add_action()/add_filter() calls inside register_hooks() (and never in a
 * constructor) means objects can be created in tests without side effects.
 */
interface Hookable {

	/**
	 * Attach this object's callbacks to WordPress hooks.
	 */
	public function register_hooks(): void;
}
