<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Query;

use Symfony\Component\Uid\Uuid;
use Turnkey\AuditClient\Event\Outcome;
use Turnkey\AuditClient\Support\Time;

/**
 * Filters for GET /api/v1/events. Every filter is optional; null means "not filtered".
 *
 * There is no service filter here: AuditQueryClient always restricts the request to the
 * configured service name (HttpConfig::serviceName), which never changes between queries.
 *
 * Audit service behaviour to keep in mind:
 *  - without startDate and endDate the service searches the current month only, unless
 *    requestId or resourceId is set: then every stored month is searched;
 *  - both bounds are inclusive and compared with the full timestamp, so for "the whole day"
 *    pass e.g. 2026-12-15 23:59:59 as endDate;
 *  - only roughly the last 13 months are searchable, older events are archived;
 *  - results are always ordered newest first; page forward with the collection's nextCursor
 *    and back with its previousCursor, both through withCursor();
 *  - a cursor only works with the filters of the search it came from, dates included (otherwise
 *    400): compute dates such as "now" once and send the same values with every page;
 *    pageSize may change between pages.
 */
final readonly class AuditEventQuery
{
    public const int MAX_PAGE_SIZE = 1000;
    private const int MAX_STRING_LENGTH = 100;

    /**
     * @param string|null                  $resourceType sent as "resource"
     * @param Uuid|null                    $resourceId   sent as "resource_id"; only together with resourceType
     * @param Uuid|null                    $actor        user ID of the actor
     * @param Uuid|null                    $clientId     OAuth client that delivered the event
     * @param Uuid|null                    $requestId    request ID shared by all events of one request chain
     * @param int|null                     $pageSize     1..1000; null: service default (100)
     * @param string|null                  $cursor       nextCursor or previousCursor of an earlier page of the same search
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string|null $resourceType = null,
        public Uuid|null $resourceId = null,
        public string|null $action = null,
        public Uuid|null $actor = null,
        public Outcome|null $outcome = null,
        public Uuid|null $clientId = null,
        public Uuid|null $requestId = null,
        public \DateTimeInterface|null $startDate = null,
        public \DateTimeInterface|null $endDate = null,
        public int|null $pageSize = null,
        public string|null $cursor = null,
    ) {
        self::assertString('resource type', $resourceType);
        self::assertString('action', $action);

        if ($resourceId !== null && ($resourceType === null || $resourceType === '')) {
            throw new \InvalidArgumentException('audit query: resource ID requires resource type');
        }

        if ($pageSize !== null && ($pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE)) {
            throw new \InvalidArgumentException(
                sprintf('audit query: page size must be between 1 and %d, got %d', self::MAX_PAGE_SIZE, $pageSize),
            );
        }

        if ($startDate !== null && $endDate !== null && $startDate > $endDate) {
            throw new \InvalidArgumentException('audit query: start date must not be after end date');
        }
    }

    /**
     * Same filters, another page.
     */
    public function withCursor(string|null $cursor): self
    {
        return new self(
            $this->resourceType,
            $this->resourceId,
            $this->action,
            $this->actor,
            $this->outcome,
            $this->clientId,
            $this->requestId,
            $this->startDate,
            $this->endDate,
            $this->pageSize,
            $cursor,
        );
    }

    /**
     * @internal used by AuditQueryClient
     *
     * @return array<string, string>
     */
    public function toQueryParams(): array
    {
        $params = [
            'resource' => $this->resourceType,
            'resource_id' => $this->resourceId?->toRfc4122(),
            'action' => $this->action,
            'actor' => $this->actor?->toRfc4122(),
            'outcome' => $this->outcome?->value,
            'client_id' => $this->clientId?->toRfc4122(),
            'request_id' => $this->requestId?->toRfc4122(),
            'start_date' => $this->startDate !== null ? Time::format(\DateTimeImmutable::createFromInterface($this->startDate)) : null,
            'end_date' => $this->endDate !== null ? Time::format(\DateTimeImmutable::createFromInterface($this->endDate)) : null,
            'page_size' => $this->pageSize !== null ? (string) $this->pageSize : null,
            'cursor' => $this->cursor,
        ];

        return array_filter($params, static fn (string|null $v): bool => $v !== null && $v !== '');
    }

    private static function assertString(string $name, string|null $value): void
    {
        if ($value === null) {
            return;
        }

        if (mb_strlen($value) > self::MAX_STRING_LENGTH) {
            throw new \InvalidArgumentException(
                sprintf('audit query: %s must be at most %d characters', $name, self::MAX_STRING_LENGTH),
            );
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException(sprintf('audit query: %s must not contain control characters', $name));
        }
    }
}
