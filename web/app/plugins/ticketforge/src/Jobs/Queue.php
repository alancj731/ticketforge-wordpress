<?php
/**
 * Background job queue.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

/**
 * Runs work later, outside the web request that triggered it.
 *
 * Sending email or calling a webhook can take seconds and can fail. Doing it inline
 * would make every ticket update slow and fragile; queued, the user gets an instant
 * response and the work is retried or logged on its own.
 *
 * Code depends on this interface, not on Action Scheduler directly, so the queue
 * library could be swapped without touching the code that uses it.
 */
interface Queue {

	public const GROUP = 'ticketforge';

	/**
	 * Run a job as soon as possible.
	 *
	 * @param string               $hook    Action fired to run the job.
	 * @param array<string, mixed> $payload JSON-serialisable data passed to the handler.
	 */
	public function enqueue( string $hook, array $payload ): void;

	/**
	 * Run a job at a given time.
	 *
	 * @param int                  $timestamp Unix time.
	 * @param string               $hook      Action fired to run the job.
	 * @param array<string, mixed> $payload   JSON-serialisable data passed to the handler.
	 */
	public function schedule( int $timestamp, string $hook, array $payload ): void;

	/**
	 * Make sure a recurring job exists (safe to call on every request).
	 *
	 * @param string $hook      Action fired to run the job.
	 * @param int    $first_run Unix time of the first run.
	 * @param int    $interval  Seconds between runs.
	 */
	public function ensure_recurring( string $hook, int $first_run, int $interval ): void;
}
