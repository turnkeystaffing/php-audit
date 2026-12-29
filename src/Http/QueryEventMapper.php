<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Http;

use Symfony\Component\Uid\Uuid;
use Turnkey\AuditClient\Event\AuditEvent;
use Turnkey\AuditClient\Event\Outcome;
use Turnkey\AuditClient\Exception\AuditQueryException;
use Turnkey\AuditClient\Query\AuditEventCollection;
use Turnkey\AuditClient\Support\Time;

/**
 * Converts the audit service query response (internal/audit/gateway/dto/query.go:
 * QueryEventsResponse / QueryEventDTO) to AuditEvent objects.
 *
 * "metadata" becomes AuditEvent::$contextData. Besides the context sent by the producer it
 * holds keys the service adds on ingestion (service, client_uuid, authenticated_user_id).
 *
 * @internal
 */
final class QueryEventMapper
{
    private function __construct()
    {
    }

    /**
     * @param array<mixed> $data decoded QueryEventsResponse
     *
     * @throws AuditQueryException
     */
    public static function toCollection(array $data): AuditEventCollection
    {
        $events = $data['events'] ?? [];
        if (!is_array($events) || !array_is_list($events)) {
            throw AuditQueryException::invalidResponse('"events" must be a list');
        }

        $items = [];
        foreach ($events as $index => $dto) {
            if (!is_array($dto)) {
                throw AuditQueryException::invalidResponse(sprintf('events[%d] must be an object', $index));
            }
            try {
                $items[] = self::map($dto);
            } catch (\UnexpectedValueException $e) {
                throw AuditQueryException::invalidResponse(sprintf('events[%d]: %s', $index, $e->getMessage()), $e);
            }
        }

        $nextCursor = $data['next_cursor'] ?? null;
        $previousCursor = $data['previous_cursor'] ?? null;

        return new AuditEventCollection(
            items: $items,
            totalCount: is_int($data['total_count'] ?? null) ? $data['total_count'] : count($items),
            pageSize: is_int($data['page_size'] ?? null) ? $data['page_size'] : 100,
            hasMore: ($data['has_more'] ?? false) === true,
            nextCursor: is_string($nextCursor) && $nextCursor !== '' ? $nextCursor : null,
            previousCursor: is_string($previousCursor) && $previousCursor !== '' ? $previousCursor : null,
        );
    }

    /**
     * @param array<mixed> $dto decoded QueryEventDTO
     *
     * @throws AuditQueryException
     */
    public static function toEvent(array $dto): AuditEvent
    {
        try {
            return self::map($dto);
        } catch (\UnexpectedValueException $e) {
            throw AuditQueryException::invalidResponse($e->getMessage(), $e);
        }
    }

    /**
     * @param array<mixed> $dto
     *
     * @throws \UnexpectedValueException
     */
    private static function map(array $dto): AuditEvent
    {
        $outcome = $dto['outcome'] ?? null;
        $ipAddress = $dto['ip_address'] ?? null;
        $metadata = $dto['metadata'] ?? null;

        return new AuditEvent(
            id: self::uuid($dto, 'id'),
            action: self::string($dto, 'action'),
            outcome: is_string($outcome) ? Outcome::tryFrom($outcome) : null,
            timestamp: self::time($dto, 'created_at'),
            requestId: self::uuid($dto, 'request_id'),
            resourceType: self::string($dto, 'resource_type'),
            userId: self::optionalUuid($dto, 'user_id'),
            resourceId: self::optionalUuid($dto, 'resource_id'),
            failureReason: is_string($dto['failure_reason'] ?? null) ? $dto['failure_reason'] : '',
            ipAddress: is_string($ipAddress) && $ipAddress !== '' ? $ipAddress : null,
            userAgent: is_string($dto['user_agent'] ?? null) ? $dto['user_agent'] : '',
            contextData: is_array($metadata) && !array_is_list($metadata) ? $metadata : [],
        );
    }

    /** @param array<mixed> $dto */
    private static function string(array $dto, string $key): string
    {
        $value = $dto[$key] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException(sprintf('"%s" must be a string', $key));
        }

        return $value;
    }

    /** @param array<mixed> $dto */
    private static function uuid(array $dto, string $key): Uuid
    {
        $value = $dto[$key] ?? null;
        if (!is_string($value) || !Uuid::isValid($value)) {
            throw new \UnexpectedValueException(sprintf('"%s" must be a UUID', $key));
        }

        return Uuid::fromString($value);
    }

    /** @param array<mixed> $dto */
    private static function optionalUuid(array $dto, string $key): Uuid|null
    {
        return ($dto[$key] ?? null) === null ? null : self::uuid($dto, $key);
    }

    /** @param array<mixed> $dto */
    private static function time(array $dto, string $key): \DateTimeImmutable
    {
        try {
            return Time::parse(self::string($dto, $key));
        } catch (\InvalidArgumentException $e) {
            throw new \UnexpectedValueException(sprintf('"%s" must be an RFC 3339 timestamp', $key), 0, $e);
        }
    }
}
