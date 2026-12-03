<?php
/**
 * Roles.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Security;

use Ticketforge\Contracts\Hookable;

/**
 * Defines Ticketforge's roles and keeps them in sync with the code.
 *
 * Roles live in the database (the wp_user_roles option), not in code. Changing this file
 * does nothing until the roles are rewritten, so, like database migrations, we store a
 * version number and re-sync when the code's version is newer.
 */
final class Roles implements Hookable {

	public const VERSION = 1;
	public const OPTION  = 'ticketforge_roles_version';

	public const MANAGER   = 'tf_manager';
	public const DEVELOPER = 'tf_developer';
	public const REPORTER  = 'tf_reporter';

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'maybe_sync' ], 2 );
	}

	/**
	 * Re-sync roles if the code is newer than the database.
	 */
	public function maybe_sync(): void {
		if ( (int) get_option( self::OPTION, 0 ) < self::VERSION ) {
			$this->sync();
		}
	}

	/**
	 * Role definitions: role => [display name, capabilities].
	 *
	 * @return array<string, array{0: string, 1: list<string>}>
	 */
	public static function definitions(): array {
		$t = Capabilities::TICKET_CAPS;

		$reporter = [
			'read',
			Capabilities::VIEW,
			$t['create'],
			$t['edit'],
			$t['edit_published'],
			$t['publish'],
			'upload_files',
		];

		$developer = array_merge(
			$reporter,
			[
				$t['edit_others'],
				Capabilities::TRANSITION_ANY,
				Capabilities::ASSIGN_ANY,
			]
		);

		$manager = array_merge(
			$developer,
			[
				$t['delete'],
				$t['delete_others'],
				$t['delete_published'],
				$t['read_private'],
				$t['edit_private'],
				$t['delete_private'],
				Capabilities::MANAGE_PROJECTS,
				Capabilities::MANAGE_SETTINGS,
				'list_users',
			]
		);

		return [
			self::MANAGER   => [ __( 'Project Manager', 'ticketforge' ), $manager ],
			self::DEVELOPER => [ __( 'Developer', 'ticketforge' ), $developer ],
			self::REPORTER  => [ __( 'Reporter', 'ticketforge' ), $reporter ],
		];
	}

	/**
	 * Every Ticketforge capability (administrators get them all).
	 *
	 * @return list<string>
	 */
	public static function all_capabilities(): array {
		return array_values(
			array_unique(
				array_merge(
					array_values( Capabilities::TICKET_CAPS ),
					[
						Capabilities::VIEW,
						Capabilities::TRANSITION_ANY,
						Capabilities::ASSIGN_ANY,
						Capabilities::MANAGE_PROJECTS,
						Capabilities::MANAGE_SETTINGS,
					]
				)
			)
		);
	}

	/**
	 * Write the roles to the database (idempotent).
	 */
	public function sync(): void {
		foreach ( self::definitions() as $role => [$name, $caps] ) {
			// Removing first guarantees that capabilities dropped from the code disappear too.
			remove_role( $role );
			add_role( $role, $name, array_fill_keys( $caps, true ) );
		}

		$admin = get_role( 'administrator' );
		if ( null !== $admin ) {
			foreach ( self::all_capabilities() as $cap ) {
				$admin->add_cap( $cap );
			}
		}

		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * Remove roles and capabilities (uninstall).
	 */
	public function remove(): void {
		foreach ( array_keys( self::definitions() ) as $role ) {
			remove_role( $role );
		}
		$admin = get_role( 'administrator' );
		if ( null !== $admin ) {
			foreach ( self::all_capabilities() as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
		delete_option( self::OPTION );
	}
}
