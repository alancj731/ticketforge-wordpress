<?php
/**
 * Custom table names.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Database;

/**
 * Fully-prefixed names of Ticketforge's custom tables (e.g. "wp_tf_tickets").
 *
 * The prefix comes from $wpdb->prefix, so tests (wptests_) and multisite (wp_2_) just work.
 */
final readonly class Tables {

	/**
	 * Ticket fields: one row per tf_ticket post.
	 *
	 * @var string
	 */
	public string $tickets;

	/**
	 * Per-project ticket number counters.
	 *
	 * @var string
	 */
	public string $sequences;

	/**
	 * Audit log of every change.
	 *
	 * @var string
	 */
	public string $activity;

	/**
	 * Users watching tickets.
	 *
	 * @var string
	 */
	public string $watchers;

	/**
	 * Build the names for a table prefix.
	 *
	 * @param string $prefix Table prefix, usually $wpdb->prefix.
	 */
	public function __construct( string $prefix ) {
		$this->tickets   = $prefix . 'tf_tickets';
		$this->sequences = $prefix . 'tf_sequences';
		$this->activity  = $prefix . 'tf_activity';
		$this->watchers  = $prefix . 'tf_watchers';
	}

	/**
	 * Every table, for uninstall and tests.
	 *
	 * @return list<string>
	 */
	public function all(): array {
		return [ $this->tickets, $this->sequences, $this->activity, $this->watchers ];
	}
}
