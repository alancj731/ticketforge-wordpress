<?php
/**
 * Bootstrap for integration tests: a real WordPress, a real database, our plugin loaded.
 *
 * The WordPress test suite (wp-phpunit) installs a fresh site into the test database,
 * then wraps every test in a database transaction that is rolled back afterwards,
 * so tests never see each other's data.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

$ticketforge_root = dirname( __DIR__ );

require_once $ticketforge_root . '/vendor/autoload.php';

// Tell wp-phpunit where our config file is.
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- How wp-phpunit is configured.

$ticketforge_tests_dir = (string) getenv( 'WP_PHPUNIT__DIR' );
require_once $ticketforge_tests_dir . '/includes/functions.php';

// Load our plugin as if it were a must-use plugin (no activation step needed).
tests_add_filter(
	'muplugins_loaded',
	static function () use ( $ticketforge_root ): void {
		// Dependencies first, in the order WordPress would load active plugins.
		require $ticketforge_root . '/web/app/plugins/action-scheduler/action-scheduler.php';
		require $ticketforge_root . '/web/app/plugins/ticketforge/ticketforge.php';
	}
);

// Start every run from an empty schema: drop leftovers from a previous run, then migrate.
tests_add_filter(
	'plugins_loaded',
	static function (): void {
		$migrator = \Ticketforge\Plugin::instance()->migrator();
		$migrator->drop_all();
		$migrator->migrate();
	},
	0
);

require $ticketforge_tests_dir . '/includes/bootstrap.php';
