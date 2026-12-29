<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Turnkey\AuditClient\Event\Outcome;
use Turnkey\AuditClient\Exception\AuditQueryException;
use Turnkey\AuditClient\Http\QueryEventMapper;

final class QueryEventMapperTest extends TestCase
{
    /** @return array<mixed> */
    public static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../Fixtures/http_query_response.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testCollectionFields(): void
    {
        $collection = QueryEventMapper::toCollection(self::fixture());

        self::assertCount(2, $collection);
        self::assertSame(1234, $collection->totalCount);
        self::assertSame(2, $collection->pageSize);
        self::assertTrue($collection->hasMore);
        self::assertSame('eyJ0IjoiMjAyNi0xMi0xNFQwODowMDowMFoifQ==', $collection->nextCursor);
        self::assertSame('eyJ0IjoiMjAyNi0xMi0xNVQxMDo0MjoxN1oifQ==', $collection->previousCursor);
        self::assertTrue($collection->hasNext());
        self::assertTrue($collection->hasPrevious());
    }

    public function testFullEvent(): void
    {
        $event = QueryEventMapper::toCollection(self::fixture())->items[0];

        self::assertSame('0193f2a1-7c4e-7b21-9d3a-5e8f1c2b4a6d', $event->id->toRfc4122());
        self::assertSame('0190a8e2-11aa-7c3d-8e4f-2b6a9c1d0e7f', $event->userId?->toRfc4122());
        self::assertSame('delete', $event->action);
        self::assertSame('contractor_location', $event->resourceType);
        self::assertSame('0192c4b7-5d6e-7f80-a1b2-c3d4e5f60718', $event->resourceId?->toRfc4122());
        self::assertSame(Outcome::Success, $event->outcome);
        self::assertSame('2026-12-15T10:42:17.123456', $event->timestamp->format('Y-m-d\TH:i:s.u'));
        self::assertSame('10.0.12.34', $event->ipAddress);
        self::assertSame('Symfony HttpClient/Curl', $event->userAgent);
        self::assertSame('0193f2a1-7c4d-7000-8000-1a2b3c4d5e6f', $event->requestId->toRfc4122());
        self::assertSame('', $event->failureReason);
        self::assertSame(['isPrivate' => true, 'path' => '/a/b'], $event->contextData['purge']);
        self::assertSame('getnative', $event->contextData['service']);
        self::assertFalse($event->critical);
    }

    public function testMinimalEvent(): void
    {
        $event = QueryEventMapper::toCollection(self::fixture())->items[1];

        self::assertNull($event->userId);
        self::assertNull($event->resourceId);
        self::assertNull($event->ipAddress);
        self::assertSame(Outcome::Failure, $event->outcome);
        self::assertSame('timeout', $event->failureReason);
        self::assertSame([], $event->contextData);
    }

    public function testLastPageHasNullCursor(): void
    {
        $collection = QueryEventMapper::toCollection([
            'events' => [], 'total_count' => 0, 'page_size' => 100, 'has_more' => false,
            'next_cursor' => null, 'previous_cursor' => null,
        ]);

        self::assertTrue($collection->isEmpty());
        self::assertFalse($collection->hasMore);
        self::assertNull($collection->nextCursor);
        self::assertNull($collection->previousCursor);
        self::assertFalse($collection->hasNext());
        self::assertFalse($collection->hasPrevious());
    }

    public function testEmptyPreviousCursorBecomesNull(): void
    {
        $data = self::fixture();
        $data['previous_cursor'] = '';

        self::assertNull(QueryEventMapper::toCollection($data)->previousCursor);
    }

    public function testUnknownOutcomeBecomesNull(): void
    {
        $dto = self::fixture()['events'][0];
        $dto['outcome'] = 'unknown';

        self::assertNull(QueryEventMapper::toEvent($dto)->outcome);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function brokenEvents(): iterable
    {
        yield 'bad id' => ['id', 'not-a-uuid', '"id" must be a UUID'];
        yield 'missing action' => ['action', null, '"action" must be a string'];
        yield 'bad resource id' => ['resource_id', 'x', '"resource_id" must be a UUID'];
        yield 'bad created_at' => ['created_at', '2026-12-15', '"created_at" must be an RFC 3339 timestamp'];
        yield 'missing request id' => ['request_id', null, '"request_id" must be a UUID'];
    }

    #[DataProvider('brokenEvents')]
    public function testBrokenEventIsInvalidResponse(string $key, mixed $value, string $message): void
    {
        $data = self::fixture();
        $data['events'][1][$key] = $value;

        $this->expectException(AuditQueryException::class);
        $this->expectExceptionMessage('audit query: invalid response: events[1]: ' . $message);

        QueryEventMapper::toCollection($data);
    }

    public function testEventsMustBeList(): void
    {
        $this->expectException(AuditQueryException::class);
        $this->expectExceptionMessage('"events" must be a list');

        QueryEventMapper::toCollection(['events' => 'nope']);
    }
}
