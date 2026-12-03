<?php
/**
 * Database transactions.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Database;

use Ticketforge\Repository\TicketRepository;

/**
 * Runs a callback atomically: either every query inside it is saved, or none is.
 *
 * WordPress has no transaction API, so we talk to MariaDB directly. If a transaction is
 * already open (e.g. inside the WordPress test suite, which wraps every test in one),
 * we use a SAVEPOINT instead, because START TRANSACTION would silently commit the outer one.
 */
final class Transaction {

	/**
	 * Current nesting depth, used to name savepoints.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Create the helper.
	 *
	 * @param \wpdb $db Database connection.
	 */
	public function __construct( private readonly \wpdb $db ) {
	}

	/**
	 * Run $callback inside a transaction and return its result.
	 *
	 * @template T
	 * @param callable $callback Work to do atomically.
	 * @return mixed Whatever the callback returns.
	 * @throws \Throwable Re-thrown after rolling back.
	 *
	 * @phpstan-param callable(): T $callback
	 * @phpstan-return T
	 */
	public function run( callable $callback ): mixed {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Transaction control statements.
		$nested    = $this->depth > 0 || '1' === (string) $this->db->get_var( 'SELECT @@in_transaction' );
		$savepoint = 'tf_savepoint_' . ( ++$this->depth );

		$this->db->query( $nested ? "SAVEPOINT {$savepoint}" : 'START TRANSACTION' );

		try {
			$result = $callback();
			$this->db->query( $nested ? "RELEASE SAVEPOINT {$savepoint}" : 'COMMIT' );
			return $result;
		} catch ( \Throwable $e ) {
			$this->db->query( $nested ? "ROLLBACK TO SAVEPOINT {$savepoint}" : 'ROLLBACK' );
			// Anything cached while the transaction was open may contain rolled-back rows.
			TicketRepository::touch();
			throw $e;
		} finally {
			--$this->depth;
		}
		// phpcs:enable
	}
}
