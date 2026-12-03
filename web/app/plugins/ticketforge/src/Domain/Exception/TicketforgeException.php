<?php
/**
 * Base exception.
 *
 * @package Ticketforge
 */

declare(strict_types=1);

namespace Ticketforge\Domain\Exception;

/**
 * Parent of every exception Ticketforge throws, so callers can catch them all at once.
 */
class TicketforgeException extends \RuntimeException {
}
