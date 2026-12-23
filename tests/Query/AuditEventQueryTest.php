<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Tests\Query;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Turnkey\AuditClient\Event\Outcome;
use Turnkey\AuditClient\Query\AuditEventQuery;

final class AuditEventQueryTest extends TestCase
{
    public function testEmptyQueryHasNoParams(): void
    {
        self::assertSame([], (new AuditEventQuery())->toQueryParams());
    }

    public function testAllFiltersAreSerialized(): void
    {
        $actor = Uuid::fromString('0190a8e2-11aa-7c3d-8e4f-2b6a9c1d0e7f');
        $client = Uuid::fromString('10000000-0000-0000-0000-000000000007');
        $query = new AuditEventQuery(
            resourceType: 'contractor',
            resourceId: Uuid::fromString('0192C4B7-5D6E-7F80-A1B2-C3D4E5F60718'),
            action: 'delete',
            actor: $actor,
            outcome: Outcome::Failure,
            clientId: $client,
            requestId: Uuid::fromString('0193F2A1-7C4D-7000-8000-1A2B3C4D5E6F'),
            startDate: new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('Europe/Kyiv')),
            endDate: new \DateTime('2026-12-15T23:59:59+00:00'),
            pageSize: 50,
            cursor: 'abc==',
        );

        self::assertSame([
            'resource' => 'contractor',
            'resource_id' => '0192c4b7-5d6e-7f80-a1b2-c3d4e5f60718',
            'action' => 'delete',
            'actor' => '0190a8e2-11aa-7c3d-8e4f-2b6a9c1d0e7f',
            'outcome' => 'failure',
            'client_id' => '10000000-0000-0000-0000-000000000007',
            'request_id' => '0193f2a1-7c4d-7000-8000-1a2b3c4d5e6f',
            'start_date' => '2026-11-30T22:00:00.000000Z',
            'end_date' => '2026-12-15T23:59:59.000000Z',
            'page_size' => '50',
            'cursor' => 'abc==',
        ], $query->toQueryParams());
    }

    public function testEmptyStringsAreSkipped(): void
    {
        $params = (new AuditEventQuery(resourceType: '', action: '', cursor: ''))->toQueryParams();

        self::assertSame([], $params);
    }

    public function testRequestIdAloneIsAllowed(): void
    {
        $requestId = Uuid::fromString('0193f2a1-7c4d-7000-8000-1a2b3c4d5e6f');

        self::assertSame(
            ['request_id' => '0193f2a1-7c4d-7000-8000-1a2b3c4d5e6f'],
            (new AuditEventQuery(requestId: $requestId))->toQueryParams(),
        );
    }

    public function testWithCursorKeepsFilters(): void
    {
        $resourceId = Uuid::v7();
        $requestId = Uuid::v7();
        $query = new AuditEventQuery(resourceType: 'contractor', resourceId: $resourceId, requestId: $requestId, pageSize: 10);

        $next = $query->withCursor('next==');

        self::assertSame('next==', $next->cursor);
        self::assertSame('contractor', $next->resourceType);
        self::assertSame($resourceId, $next->resourceId);
        self::assertSame($requestId, $next->requestId);
        self::assertSame(10, $next->pageSize);
        self::assertNull($query->cursor);
        self::assertNull($next->withCursor(null)->cursor);
    }

    /** @return iterable<string, array{\Closure(): AuditEventQuery, string}> */
    public static function invalidQueries(): iterable
    {
        yield 'page size 0' => [static fn () => new AuditEventQuery(pageSize: 0), 'page size'];
        yield 'page size 1001' => [static fn () => new AuditEventQuery(pageSize: 1001), 'page size'];
        yield 'long action' => [static fn () => new AuditEventQuery(action: str_repeat('a', 101)), 'action'];
        yield 'resource id without type' => [static fn () => new AuditEventQuery(resourceId: Uuid::v7()), 'resource type'];
        yield 'resource id with empty type' => [
            static fn () => new AuditEventQuery(resourceType: '', resourceId: Uuid::v7()),
            'resource type',
        ];
        yield 'control char' => [static fn () => new AuditEventQuery(resourceType: "a\nb"), 'resource type'];
        yield 'dates reversed' => [
            static fn () => new AuditEventQuery(
                startDate: new \DateTimeImmutable('2026-12-02'),
                endDate: new \DateTimeImmutable('2026-12-01'),
            ),
            'start date',
        ];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidQueryIsRejected(\Closure $build, string $messageFragment): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($messageFragment);

        $build();
    }

    public function testBoundaryPageSizesAreAccepted(): void
    {
        self::assertSame('1', (new AuditEventQuery(pageSize: 1))->toQueryParams()['page_size']);
        self::assertSame('1000', (new AuditEventQuery(pageSize: 1000))->toQueryParams()['page_size']);
    }
}
