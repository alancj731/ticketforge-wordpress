<?php
/**
 * Plugin Name:       Ticketforge
 * Plugin URI:        https://github.com/your-name/ticketforge
 * Description:       Jira-style issue tracking for WordPress: projects, tickets, workflows, Kanban boards and a REST API.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Requires Plugins:  action-scheduler
 * Author:            Ticketforge contributors
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       ticketforge
 * Domain Path:       /languages
 *
 * This file is the plugin's entry point. WordPress reads the header above to list the plugin,
 * then includes this file on every request while the plugin is active. Keep it tiny: real
 * work happens in classes under src/, loaded by Composer's PSR-4 autoloader.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge;

// Never run this file directly (e.g. https://example.com/app/plugins/ticketforge/ticketforge.php).
defined( 'ABSPATH' ) || exit;

const VERSION     = '0.1.0';
const PLUGIN_FILE = __FILE__;

/*
 * Classes are autoloaded by the project's Composer autoloader (see "autoload" in composer.json).
 * If it is missing, fail loudly in the admin instead of with a fatal error.
 */
if ( ! class_exists( Plugin::class ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Ticketforge: classes not found. Run "composer install".', 'ticketforge' )
				. '</p></div>';
		}
	);
	return;
}

register_activation_hook( __FILE__, [ Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Plugin::class, 'deactivate' ] );

// Boot once every plugin is loaded, so we can safely integrate with other plugins.
add_action( 'plugins_loaded', [ Plugin::instance(), 'boot' ] );
