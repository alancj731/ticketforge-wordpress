<?php
/**
 * Action Scheduler queue.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

/**
 * Queue backed by Action Scheduler (the job library WooCommerce uses).
 *
 * Jobs are rows in the actionscheduler_actions table: they survive restarts, failures
 * are logged, and you can inspect them under Tools → Scheduled Actions or with
 * `wp action-scheduler`. A runner (WP-Cron, or our cron container) picks them up.
 */
final class ActionSchedulerQueue implements Queue {

	/**
	 * Run a job as soon as possible.
	 *
	 * @param string               $hook    Action fired to run the job.
	 * @param array<string, mixed> $payload Data for the handler.
	 */
	public function enqueue( string $hook, array $payload ): void {
		// Action Scheduler calls the hook with the args array spread as parameters, so the
		// payload is wrapped: the handler receives it as one array argument.
		as_enqueue_async_action( $hook, [ $payload ], self::GROUP );
	}

	/**
	 * Run a job at a given time.
	 *
	 * @param int                  $timestamp Unix time.
	 * @param string               $hook      Action fired to run the job.
	 * @param array<string, mixed> $payload   Data for the handler.
	 */
	public function schedule( int $timestamp, string $hook, array $payload ): void {
		as_schedule_single_action( $timestamp, $hook, [ $payload ], self::GROUP );
	}

	/**
	 * Make sure a recurring job exists.
	 *
	 * @param string $hook      Action fired to run the job.
	 * @param int    $first_run Unix time of the first run.
	 * @param int    $interval  Seconds between runs.
	 */
	public function ensure_recurring( string $hook, int $first_run, int $interval ): void {
		if ( false === as_has_scheduled_action( $hook, null, self::GROUP ) ) {
			as_schedule_recurring_action( $first_run, $interval, $hook, [], self::GROUP, true );
		}
	}
}
