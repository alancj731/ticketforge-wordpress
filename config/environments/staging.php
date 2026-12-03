<?php
/**
 * Staging overrides: production-like, but hidden from search engines.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

use Roots\WPConfig\Config;

Config::define( 'DISALLOW_INDEXING', true );
