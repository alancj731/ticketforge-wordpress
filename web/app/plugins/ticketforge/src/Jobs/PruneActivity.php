<?php
/**
 * Activity log housekeeping.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Jobs;

use DateTimeImmutable;
use DateTimeZone;
use Ticketforge\Repository\ActivityRepository;
use Ticketforge\Settings\Settings;

/**
 * Recurring job (daily): delete activity older than the retention setting.
 *
 * Deletes in batches: one giant DELETE would lock the table and stall every other
 * request for as long as it runs.
 */
final class PruneActivity {

	public const HOOK        = 'ticketforge/job/prune';
	public const BATCH       = 5000;
	public const MAX_BATCHES = 20;

	/**
	 * Create the job.
	 *
	 * @param ActivityRepository $activity Activity storage.
	 */
	public function __construct( private readonly ActivityRepository $activity ) {
	}

	/**
	 * Run the job.
	 *
	 * @param DateTimeImmutable|null $now Current time (tests pass one in).
	 * @return int Rows deleted.
	 */
	public function handle( ?DateTimeImmutable $now = null ): int {
		$now  ??= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$before = $now->modify( '-' . Settings::load()->activity_retention_days . ' days' );

		$deleted = 0;
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$rows     = $this->activity->prune( $before, self::BATCH );
			$deleted += $rows;
			if ( $rows < self::BATCH ) {
				break;
			}
		}
		return $deleted;
	}
}
