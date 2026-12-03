<?php
/**
 * Development overrides: show every error, never cache, never index.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

use Roots\WPConfig\Config;

Config::define( 'WP_DEBUG', true );
Config::define( 'WP_DEBUG_DISPLAY', true );

// Show fatal errors immediately instead of the friendly "critical error" screen.
Config::define( 'WP_DISABLE_FATAL_ERROR_HANDLER', true );

// Load unminified core JS/CSS and record SQL queries for debugging.
Config::define( 'SCRIPT_DEBUG', true );
Config::define( 'SAVEQUERIES', true );

// Ask search engines not to index (roots/bedrock-disallow-indexing reads this).
Config::define( 'DISALLOW_INDEXING', true );

ini_set( 'display_errors', '1' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed

// Turn off theme caches (theme.json, block pattern file lists) so edits show up immediately.
Config::define( 'WP_DEVELOPMENT_MODE', 'theme' );
