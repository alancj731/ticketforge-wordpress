<?php
/**
 * Configuration for the WordPress integration test suite.
 *
 * Tests run against a SEPARATE database (wordpress_test): the suite empties it on every run.
 * Defaults match the Docker dev stack; CI overrides them with environment variables.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Constants defined by WordPress itself.

define( 'ABSPATH', dirname( __DIR__ ) . '/web/wp/' );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ? getenv( 'WP_TESTS_DB_NAME' ) : 'wordpress_test' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ? getenv( 'WP_TESTS_DB_USER' ) : 'wordpress' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ? getenv( 'WP_TESTS_DB_PASSWORD' ) : 'wordpress' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ? getenv( 'WP_TESTS_DB_HOST' ) : 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Ticketforge Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

// The theme directory lives in our Bedrock-style content dir.
define( 'WP_CONTENT_DIR', dirname( __DIR__ ) . '/web/app' );

// That folder may hold the Redis object-cache drop-in. Tests must not read the dev site's
// cache (or flush it): the drop-in falls back to WordPress's per-request memory cache.
define( 'WP_REDIS_DISABLED', true );

// Tests exercise the Ticketforge plugin in isolation: don't load the site's must-use plugins
// (they depend on Bedrock's config, which the test installer doesn't load).
define( 'WPMU_PLUGIN_DIR', __DIR__ . '/fixtures/mu-plugins' );
define( 'WP_DEFAULT_THEME', 'twentytwentyfive' );
