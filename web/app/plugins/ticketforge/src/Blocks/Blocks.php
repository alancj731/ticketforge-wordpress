<?php
/**
 * Block registration.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Blocks;

use Ticketforge\Contracts\Hookable;
use Ticketforge\Plugin;

use const Ticketforge\PLUGIN_FILE;

/**
 * Registers the plugin's blocks from the compiled build/blocks folder.
 *
 * `npm run build` compiles blocks/* (JS, SCSS) into build/blocks and writes a
 * blocks-manifest.php listing every block.json, so WordPress can register all blocks with
 * one call and without reading and parsing each JSON file on every request.
 */
final class Blocks implements Hookable {

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'register' ] );
		add_filter( 'block_categories_all', [ $this, 'category' ] );
		add_action( 'admin_notices', [ $this, 'missing_build_notice' ] );
	}

	/**
	 * Register the shared UI stylesheet and every block.
	 */
	public function register(): void {
		// Badges, forms and tables shared by several blocks; blocks list it in block.json "style".
		wp_register_style( 'ticketforge-ui', plugins_url( 'assets/ui.css', PLUGIN_FILE ), [], Plugin::asset_version( 'assets/ui.css' ) );

		if ( ! self::is_built() ) {
			return;
		}
		wp_register_block_types_from_metadata_collection( self::build_dir(), self::build_dir() . '/blocks-manifest.php' );
	}

	/**
	 * Our block category in the inserter.
	 *
	 * @param array<int, array<string, mixed>> $categories Categories.
	 * @return array<int, array<string, mixed>>
	 */
	public function category( array $categories ): array {
		array_unshift(
			$categories,
			[
				'slug'  => 'ticketforge',
				'title' => __( 'Ticketforge', 'ticketforge' ),
				'icon'  => null,
			]
		);
		return $categories;
	}

	/**
	 * Tell developers why the blocks are missing.
	 */
	public function missing_build_notice(): void {
		if ( self::is_built() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Ticketforge blocks are not built yet. Run "make assets" (or "npm run build").', 'ticketforge' ) . '</p></div>';
	}

	/**
	 * Has `npm run build` been run?
	 */
	public static function is_built(): bool {
		return is_readable( self::build_dir() . '/blocks-manifest.php' );
	}

	/**
	 * Absolute path of the compiled blocks.
	 */
	private static function build_dir(): string {
		return plugin_dir_path( PLUGIN_FILE ) . 'build/blocks';
	}
}
