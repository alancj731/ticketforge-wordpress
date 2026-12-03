<?php
/**
 * Ticketforge theme setup.
 *
 * Block themes need very little PHP: design tokens live in theme.json, page layouts in
 * templates/*.html, and anything translatable or dynamic in patterns/*.php.
 *
 * @package Ticketforge\Theme
 */

declare(strict_types=1);

namespace Ticketforge\Theme;

const VERSION = '0.1.0';

// The few styles theme.json can't express. Loaded in the editor too, so it matches the site.
add_action(
	'after_setup_theme',
	static function (): void {
		add_editor_style( 'assets/theme.css' );
	}
);

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		// Version = file modification time, so browsers re-download it whenever it changes.
		$mtime = filemtime( get_theme_file_path( 'assets/theme.css' ) );
		wp_enqueue_style( 'ticketforge-theme', get_theme_file_uri( 'assets/theme.css' ), [], false === $mtime ? VERSION : (string) $mtime );
	}
);

add_action(
	'init',
	static function (): void {
		register_block_pattern_category( 'ticketforge', [ 'label' => __( 'Ticketforge', 'ticketforge-theme' ) ] );
	}
);
