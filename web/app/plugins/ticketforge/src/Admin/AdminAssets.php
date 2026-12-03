<?php
/**
 * Admin styles.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Admin;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Plugin;
use Ticketforge\PostType\TicketPostType;

use const Ticketforge\PLUGIN_FILE;

/**
 * Loads admin.css only where it is needed: every asset loaded on every screen slows down
 * all of wp-admin for everyone.
 */
final class AdminAssets implements Hookable {

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/**
	 * Enqueue on Ticketforge screens and the dashboard.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		$screen = get_current_screen();
		$ours   = null !== $screen && ( TicketPostType::POST_TYPE === $screen->post_type || 'dashboard' === $screen->base );
		if ( ! $ours && 'index.php' !== $hook_suffix ) {
			return;
		}
		// The version busts browser caches whenever the plugin is updated.
		wp_enqueue_style( 'ticketforge-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), [], Plugin::asset_version( 'assets/admin.css' ) );
	}
}
