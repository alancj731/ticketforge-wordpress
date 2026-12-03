<?php
/**
 * Ticket search criteria.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain;

/**
 * Filters, sorting and pagination for listing tickets.
 *
 * Built with named arguments, so call sites read like a sentence:
 *
 *     new TicketQuery( project_id: 3, statuses: [ Status::Todo ], per_page: 20 );
 */
final readonly class TicketQuery {

	public const ORDER_BY     = [ 'priority', 'updated', 'created', 'number', 'due_date' ];
	public const MAX_PER_PAGE = 100;

	/**
	 * Page size, clamped to 1..MAX_PER_PAGE.
	 *
	 * @var int
	 */
	public int $per_page;

	/**
	 * Page number, at least 1.
	 *
	 * @var int
	 */
	public int $page;

	/**
	 * Sort column (whitelisted).
	 *
	 * @var string
	 */
	public string $order_by;

	/**
	 * Create criteria.
	 *
	 * @param int|null         $project_id  Only this project.
	 * @param list<Status>     $statuses    Any of these statuses (empty = all).
	 * @param list<TicketType> $types       Any of these types.
	 * @param list<Priority>   $priorities  Any of these priorities.
	 * @param int|null         $assignee_id Assigned to this user.
	 * @param bool             $unassigned  Only tickets without an assignee.
	 * @param int|null         $reporter_id Reported by this user.
	 * @param int|null         $parent_id   Children of this epic.
	 * @param int|null         $label_id    Has this label (term ID).
	 * @param string           $search      Text in title/description, or an exact key like WEB-42.
	 * @param bool             $open_only   Exclude Done tickets.
	 * @param string|null      $due_before  Due strictly before this date (Y-m-d).
	 * @param string           $order_by    One of ORDER_BY.
	 * @param bool             $descending  Sort direction.
	 * @param int              $page        Page number.
	 * @param int              $per_page    Page size.
	 */
	public function __construct(
		public ?int $project_id = null,
		public array $statuses = [],
		public array $types = [],
		public array $priorities = [],
		public ?int $assignee_id = null,
		public bool $unassigned = false,
		public ?int $reporter_id = null,
		public ?int $parent_id = null,
		public ?int $label_id = null,
		public string $search = '',
		public bool $open_only = false,
		public ?string $due_before = null,
		string $order_by = 'priority',
		public bool $descending = true,
		int $page = 1,
		int $per_page = 25,
	) {
		$this->order_by = in_array( $order_by, self::ORDER_BY, true ) ? $order_by : 'priority';
		$this->page     = max( 1, $page );
		$this->per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
	}
}
