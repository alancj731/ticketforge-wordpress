<?php
/**
 * Paginated result.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * One page of results plus what's needed to render pagination.
 *
 * @template T
 */
final readonly class ResultPage {

	/**
	 * Create a page.
	 *
	 * @param list<T> $items    Items on this page.
	 * @param int     $total    Total matching items.
	 * @param int     $page     Current page (1-based).
	 * @param int     $per_page Page size.
	 */
	public function __construct(
		public array $items,
		public int $total,
		public int $page,
		public int $per_page,
	) {
	}

	/**
	 * Number of pages.
	 */
	public function total_pages(): int {
		return $this->per_page > 0 ? (int) ceil( $this->total / $this->per_page ) : 0;
	}
}
