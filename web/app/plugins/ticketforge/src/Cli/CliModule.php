<?php
/**
 * WP-CLI registration.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Cli;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Plugin;
use WP_CLI;

/**
 * Registers `wp ticketforge ...` commands, but only when WordPress runs under WP-CLI.
 */
final class CliModule implements Hookable {

	/**
	 * Create the module.
	 *
	 * @param Plugin $plugin Composition root, to build command objects with their dependencies.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		add_action( 'cli_init', [ $this, 'register_commands' ] );
	}

	/**
	 * Register the commands. WP-CLI builds help text from each method's docblock.
	 */
	public function register_commands(): void {
		$plugin = $this->plugin;

		WP_CLI::add_command( 'ticketforge', new TicketforgeCommand( $plugin->migrator(), $plugin->ticket_repository(), $plugin->projects(), new Seeder( $plugin ) ) );
		WP_CLI::add_command( 'ticketforge project', new ProjectCommand( $plugin->projects() ) );
		WP_CLI::add_command( 'ticketforge ticket', new TicketCommand( $plugin->tickets(), $plugin->ticket_repository(), $plugin->projects() ) );
	}
}
