<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Tests\Query;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Turnkey\AuditClient\Query\AuditEventCollection;

final class AuditEventCollectionTest extends TestCase
{
    /** @return iterable<string, array{bool, string|null, string|null, bool, bool}> */
    public static function cursors(): iterable
    {
        yield 'first page of several' => [true, 'next', null, true, false];
        yield 'middle page' => [true, 'next', 'prev', true, true];
        yield 'last page' => [false, null, 'prev', false, true];
        yield 'single page' => [false, null, null, false, false];
    }

    #[DataProvider('cursors')]
    public function testHasNextAndHasPrevious(
        bool $hasMore,
        string|null $nextCursor,
        string|null $previousCursor,
        bool $expectNext,
        bool $expectPrevious,
    ): void {
        $collection = new AuditEventCollection(hasMore: $hasMore, nextCursor: $nextCursor, previousCursor: $previousCursor);

        self::assertSame($expectNext, $collection->hasNext());
        self::assertSame($expectPrevious, $collection->hasPrevious());
    }

    public function testHasMoreWithoutCursorIsNoNextPage(): void
    {
        self::assertFalse((new AuditEventCollection(hasMore: true))->hasNext());
    }
}
