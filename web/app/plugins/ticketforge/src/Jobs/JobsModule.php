<?php
/**
 * Job wiring.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use DateTimeImmutable;
use Ticketforge\Contracts\Hookable;
use Ticketforge\Plugin;

/**
 * Connects job hooks to their handlers and keeps the recurring jobs scheduled.
 *
 * Handlers are created only when a job actually runs (inside the closures), so normal
 * page views don't pay for building them.
 */
final class JobsModule implements Hookable {

	/**
	 * Create the module.
	 *
	 * @param Plugin $plugin Service container.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Attach hooks.
	 */
	public function register_hooks(): void {
		add_action(
			SendNotifications::HOOK,
			function ( array $payload ): void {
				$this->plugin->notification_job()->handle( EventPayload::from_array( $payload ) );
			}
		);
		add_action(
			DeliverWebhook::HOOK,
			function ( array $payload ): void {
				$this->plugin->webhook_job()->handle( EventPayload::from_array( $payload ) );
			}
		);
		add_action(
			SendDigest::HOOK,
			function (): void {
				$this->plugin->digest_job()->handle();
			}
		);
		add_action(
			PruneActivity::HOOK,
			function (): void {
				$this->plugin->prune_job()->handle();
			}
		);

		add_action( 'action_scheduler_init', [ $this, 'schedule_recurring' ] );
	}

	/**
	 * Make sure the daily jobs exist. Checked only by cron runs, wp-admin and WP-CLI, so
	 * front-end page views don't run these queries.
	 */
	public function schedule_recurring(): void {
		if ( ! ( wp_doing_cron() || is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			return;
		}
		$queue = $this->plugin->queue();
		$queue->ensure_recurring( SendDigest::HOOK, self::next( '07:00' ), DAY_IN_SECONDS );
		$queue->ensure_recurring( PruneActivity::HOOK, self::next( '03:30' ), DAY_IN_SECONDS );
	}

	/**
	 * The next occurrence of a time of day in the site's timezone.
	 *
	 * @param string $time "HH:MM".
	 */
	public static function next( string $time ): int {
		$now = new DateTimeImmutable( 'now', wp_timezone() );
		$at  = new DateTimeImmutable( 'today ' . $time, wp_timezone() );
		return ( $at > $now ? $at : $at->modify( '+1 day' ) )->getTimestamp();
	}
}
