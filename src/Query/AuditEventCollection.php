<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Query;

use Turnkey\AuditClient\Event\AuditEvent;

/**
 * One page of events returned by GET /api/v1/events, newest first.
 *
 * @implements \IteratorAggregate<int, AuditEvent>
 */
final readonly class AuditEventCollection implements \IteratorAggregate, \Countable
{
    /**
     * @param list<AuditEvent> $items      events of this page
     * @param int              $totalCount events matching the filters across all pages
     * @param int              $pageSize   page size applied by the service (limit)
     * @param bool             $hasMore    the service reports a next page; it may turn out empty
     *                                     when the total is an exact multiple of the page size
     * @param string|null      $nextCursor pass to AuditEventQuery::withCursor() for the next page;
     *                                     null when there is none
     */
    public function __construct(
        public array $items = [],
        public int $totalCount = 0,
        public int $pageSize = 100,
        public bool $hasMore = false,
        public string|null $nextCursor = null,
    ) {
    }

    /** @return \ArrayIterator<int, AuditEvent> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    /** Number of events on this page (not totalCount). */
    public function count(): int
    {
        return count($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }
}
