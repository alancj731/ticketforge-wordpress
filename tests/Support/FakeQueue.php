<?php
/**
 * In-memory queue for tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Support;

use Ticketforge\Jobs\Queue;

/**
 * Records jobs instead of storing them, so tests can assert what would run.
 */
final class FakeQueue implements Queue {

	/**
	 * Jobs pushed so far.
	 *
	 * @var list<array{hook: string, payload: array<string, mixed>, at: int}>
	 */
	public array $jobs = [];

	/**
	 * Record an immediate job.
	 *
	 * @param string               $hook    Hook.
	 * @param array<string, mixed> $payload Payload.
	 */
	public function enqueue( string $hook, array $payload ): void {
		$this->jobs[] = [
			'hook'    => $hook,
			'payload' => $payload,
			'at'      => time(),
		];
	}

	/**
	 * Record a delayed job.
	 *
	 * @param int                  $timestamp Unix time.
	 * @param string               $hook      Hook.
	 * @param array<string, mixed> $payload   Payload.
	 */
	public function schedule( int $timestamp, string $hook, array $payload ): void {
		$this->jobs[] = [
			'hook'    => $hook,
			'payload' => $payload,
			'at'      => $timestamp,
		];
	}

	/**
	 * Recurring jobs are not recorded.
	 *
	 * @param string $hook      Hook.
	 * @param int    $first_run First run.
	 * @param int    $interval  Interval.
	 */
	public function ensure_recurring( string $hook, int $first_run, int $interval ): void {
	}

	/**
	 * Jobs for one hook.
	 *
	 * @param string $hook Hook.
	 * @return list<array{hook: string, payload: array<string, mixed>, at: int}>
	 */
	public function for_hook( string $hook ): array {
		return array_values( array_filter( $this->jobs, static fn ( array $job ): bool => $hook === $job['hook'] ) );
	}
}
