<?php
/**
 * User lookups.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Service;

use Ticketforge\Security\Capabilities;
use WP_User;

/**
 * Who can be assigned to tickets, and what they are called.
 */
final class UserDirectory {

	/**
	 * Display names already looked up during this request.
	 *
	 * @var array<int, string>
	 */
	private array $names = [];

	/**
	 * Users who can see the workspace (and therefore work on tickets), by name.
	 *
	 * @return list<WP_User>
	 */
	public function assignable(): array {
		return array_values(
			get_users(
				[
					'capability' => Capabilities::VIEW,
					'orderby'    => 'display_name',
					'number'     => 500,
				]
			)
		);
	}

	/**
	 * Display name for a user ID ('' for none, "Unknown user" for deleted users).
	 *
	 * @param int|null $user_id User ID.
	 */
	public function name( ?int $user_id ): string {
		if ( null === $user_id || $user_id <= 0 ) {
			return '';
		}
		if ( ! isset( $this->names[ $user_id ] ) ) {
			$user                    = get_userdata( $user_id );
			$this->names[ $user_id ] = false === $user ? __( 'Unknown user', 'ticketforge' ) : $user->display_name;
		}
		return $this->names[ $user_id ];
	}
}
