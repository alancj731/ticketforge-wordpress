<?php
/**
 * Application configuration: the real "wp-config.php".
 *
 * Every value that differs between environments (database credentials, URLs,
 * secrets) comes from ENVIRONMENT VARIABLES, never from committed files.
 * This is the "config" factor of the Twelve-Factor App (https://12factor.net/config).
 *
 *  - In development, variables are read from the .env file in the project root.
 *  - In production, the container receives real environment variables
 *    (from the server's .env via Docker Compose), and no .env exists in the image.
 *
 * Environment-specific tweaks live in config/environments/{WP_ENV}.php.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

use Roots\WPConfig\Config;
use function Env\env;

$root_dir    = dirname( __DIR__ );
$webroot_dir = $root_dir . '/web';

/*
 * 1. Load .env (if present) into the process environment.
 *    "Unsafe" means it uses putenv(), so getenv() (used by Env\env()) can see the values.
 *    "Immutable" means real environment variables always win over the file.
 */
if ( file_exists( $root_dir . '/.env' ) ) {
	$dotenv = Dotenv\Dotenv::createUnsafeImmutable( $root_dir );
	$dotenv->load();
	$dotenv->required( [ 'WP_HOME', 'WP_SITEURL', 'DB_NAME', 'DB_USER' ] );
}

/*
 * 2. Environment name: development | staging | production.
 */
Config::define( 'WP_ENV', env( 'WP_ENV' ) ?? 'production' );
Config::define( 'WP_ENVIRONMENT_TYPE', env( 'WP_ENVIRONMENT_TYPE' ) ?? Config::get( 'WP_ENV' ) );

/*
 * 3. URLs. WP_HOME is the site address; WP_SITEURL is where core lives (/wp).
 */
Config::define( 'WP_HOME', env( 'WP_HOME' ) );
Config::define( 'WP_SITEURL', env( 'WP_SITEURL' ) );

/*
 * 4. Custom content directory: /web/app instead of /wp-content.
 *    Core (/web/wp) is disposable and fully managed by Composer.
 */
Config::define( 'CONTENT_DIR', '/app' );
Config::define( 'WP_CONTENT_DIR', $webroot_dir . Config::get( 'CONTENT_DIR' ) );
Config::define( 'WP_CONTENT_URL', Config::get( 'WP_HOME' ) . Config::get( 'CONTENT_DIR' ) );

/*
 * 5. Database.
 */
Config::define( 'DB_NAME', env( 'DB_NAME' ) );
Config::define( 'DB_USER', env( 'DB_USER' ) );
Config::define( 'DB_PASSWORD', (string) env( 'DB_PASSWORD' ) );
Config::define( 'DB_HOST', env( 'DB_HOST' ) ?? 'localhost' );
Config::define( 'DB_CHARSET', 'utf8mb4' );
Config::define( 'DB_COLLATE', '' );
$table_prefix = env( 'DB_PREFIX' ) ?? 'wp_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads this global.

/*
 * 6. Authentication keys and salts. Generate them with `make env` (or https://roots.io/salts.html).
 */
Config::define( 'AUTH_KEY', env( 'AUTH_KEY' ) );
Config::define( 'SECURE_AUTH_KEY', env( 'SECURE_AUTH_KEY' ) );
Config::define( 'LOGGED_IN_KEY', env( 'LOGGED_IN_KEY' ) );
Config::define( 'NONCE_KEY', env( 'NONCE_KEY' ) );
Config::define( 'AUTH_SALT', env( 'AUTH_SALT' ) );
Config::define( 'SECURE_AUTH_SALT', env( 'SECURE_AUTH_SALT' ) );
Config::define( 'LOGGED_IN_SALT', env( 'LOGGED_IN_SALT' ) );
Config::define( 'NONCE_SALT', env( 'NONCE_SALT' ) );

/*
 * 7. Hardening & behaviour shared by every environment.
 */
// Composer + CI own updates, not WordPress itself.
Config::define( 'AUTOMATIC_UPDATER_DISABLED', true );
// No theme/plugin code editor and no installing plugins from wp-admin: code only arrives via deploys.
Config::define( 'DISALLOW_FILE_EDIT', true );
Config::define( 'DISALLOW_FILE_MODS', true );
Config::define( 'DISABLE_WP_CRON', env( 'DISABLE_WP_CRON' ) ?? false );
Config::define( 'WP_POST_REVISIONS', env( 'WP_POST_REVISIONS' ) ?? 10 );
Config::define( 'WP_DEFAULT_THEME', 'ticketforge-theme' );

/*
 * 8. Errors. Production default: log, never display.
 *    PHP's error_log already points at stderr in the official Docker image,
 *    so errors show up in `docker compose logs`. That is the twelve-factor "logs" factor.
 */
Config::define( 'WP_DEBUG', false );
Config::define( 'WP_DEBUG_DISPLAY', false );
Config::define( 'WP_DEBUG_LOG', false );
Config::define( 'SCRIPT_DEBUG', false );
ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed

/*
 * 9. Redis object cache (used by the redis-cache plugin when it is enabled).
 */
Config::define( 'WP_REDIS_HOST', env( 'WP_REDIS_HOST' ) ?? 'redis' );
Config::define( 'WP_REDIS_PORT', env( 'WP_REDIS_PORT' ) ?? 6379 );
Config::define( 'WP_REDIS_PREFIX', env( 'WP_REDIS_PREFIX' ) ?? 'ticketforge' );
Config::define( 'WP_REDIS_DISABLED', env( 'WP_REDIS_DISABLED' ) ?? false );

/*
 * 10. Reverse proxies / load balancers that terminate TLS (e.g. Cloudflare in front of Caddy).
 */
if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) {
	$_SERVER['HTTPS'] = 'on';
}

/*
 * 11. Per-environment overrides.
 */
$ticketforge_env_config = __DIR__ . '/environments/' . Config::get( 'WP_ENV' ) . '.php';
if ( file_exists( $ticketforge_env_config ) ) {
	require_once $ticketforge_env_config;
}

Config::apply();

/*
 * Bootstrap WordPress: absolute path to the core directory.
 */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $webroot_dir . '/wp/' );
}
