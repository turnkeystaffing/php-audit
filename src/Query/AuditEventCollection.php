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
     * Events are newest first, also on a page opened with previousCursor.
     *
     * @param list<AuditEvent> $items          events of this page
     * @param int              $totalCount     events matching the filters across all pages
     * @param int              $pageSize       page size applied by the service (limit)
     * @param bool             $hasMore        a next page exists
     * @param string|null      $nextCursor     pass to AuditEventQuery::withCursor() for the next page;
     *                                         null when there is none
     * @param string|null      $previousCursor pass to AuditEventQuery::withCursor() for the previous
     *                                         page; null on the first page and on an empty page
     */
    public function __construct(
        public array $items = [],
        public int $totalCount = 0,
        public int $pageSize = 100,
        public bool $hasMore = false,
        public string|null $nextCursor = null,
        public string|null $previousCursor = null,
    ) {
    }

    public function hasNext(): bool
    {
        return $this->hasMore && $this->nextCursor !== null;
    }

    public function hasPrevious(): bool
    {
        return $this->previousCursor !== null;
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
