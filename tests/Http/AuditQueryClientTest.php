<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Tests\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Uid\Uuid;
use Turnkey\AuditClient\Event\Outcome;
use Turnkey\AuditClient\Exception\AuditQueryException;
use Turnkey\AuditClient\Query\AuditEventQuery;
use Turnkey\AuditClient\Tests\Support\FixedTokenProvider;
use Turnkey\AuditClient\Tests\Support\HttpScenario;
use Turnkey\AuditClient\Tests\Support\RecordingLogger;

final class AuditQueryClientTest extends TestCase
{
    private static function ok(): MockResponse
    {
        return new MockResponse(
            (string) file_get_contents(__DIR__ . '/../Fixtures/http_query_response.json'),
            ['http_code' => 200],
        );
    }

    public function testSendsGetWithFiltersAndBearerToken(): void
    {
        $http = HttpScenario::of(self::ok());

        $http->queryClient()->getEvents(new AuditEventQuery(
            resourceType: 'contractor',
            outcome: Outcome::Success,
            endDate: new \DateTimeImmutable('2026-12-15T23:59:59+02:00'),
            pageSize: 2,
        ));

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('GET', $request['method']);
        $parts = parse_url($request['url']);
        self::assertSame('https://audit.example.com/api/v1/events', $parts['scheme'] . '://' . $parts['host'] . $parts['path']);
        parse_str($parts['query'] ?? '', $query);
        self::assertSame([
            'resource' => 'contractor',
            'outcome' => 'success',
            'end_date' => '2026-12-15T21:59:59.000000Z',
            'page_size' => '2',
            'service' => 'getnative',
        ], $query);
        self::assertContains('Authorization: Bearer test-token', $request['headers']);
        self::assertContains('Accept: application/json', $request['headers']);
        self::assertSame(0, $request['options']['max_redirects']);
        self::assertEquals(10.0, $request['options']['timeout']);
    }

    public function testServiceFromConfigIsAlwaysSent(): void
    {
        $http = HttpScenario::of(self::ok());

        $http->queryClient()->getEvents(new AuditEventQuery());

        parse_str(parse_url($http->requests[0]['url'], PHP_URL_QUERY) ?: '', $query);
        self::assertSame(['service' => 'getnative'], $query);
    }

    public function testSendsRequestIdAndResourceIdFilters(): void
    {
        $http = HttpScenario::of(self::ok());

        $http->queryClient()->getEvents(new AuditEventQuery(
            resourceType: 'contractor_location',
            resourceId: Uuid::fromString('0192c4b7-5d6e-7f80-a1b2-c3d4e5f60718'),
            requestId: Uuid::fromString('0193f2a1-7c4d-7000-8000-1a2b3c4d5e6f'),
        ));

        parse_str(parse_url($http->requests[0]['url'], PHP_URL_QUERY) ?: '', $query);
        self::assertSame([
            'resource' => 'contractor_location',
            'resource_id' => '0192c4b7-5d6e-7f80-a1b2-c3d4e5f60718',
            'request_id' => '0193f2a1-7c4d-7000-8000-1a2b3c4d5e6f',
            'service' => 'getnative',
        ], $query);
    }

    public function testParsesResponseIntoCollection(): void
    {
        $collection = HttpScenario::of(self::ok())->queryClient()->getEvents();

        self::assertCount(2, $collection);
        self::assertSame(1234, $collection->totalCount);
        self::assertSame(2, $collection->pageSize);
        self::assertTrue($collection->hasMore);
        self::assertNotNull($collection->nextCursor);
        self::assertTrue($collection->hasPrevious());
        self::assertSame('eyJ0IjoiMjAyNi0xMi0xNVQxMDo0MjoxN1oifQ==', $collection->previousCursor);
        self::assertSame('delete', $collection->items[0]->action);
    }

    public function testPreviousCursorIsSentAsCursor(): void
    {
        $http = HttpScenario::of(self::ok());
        $client = $http->queryClient();
        $query = new AuditEventQuery(resourceType: 'contractor', pageSize: 2);

        $page = $client->getEvents($query);
        self::assertNotNull($page->previousCursor);
        $client->getEvents($query->withCursor($page->previousCursor));

        self::assertCount(2, $http->requests);
        parse_str(parse_url($http->requests[1]['url'], PHP_URL_QUERY) ?: '', $params);
        self::assertSame([
            'resource' => 'contractor',
            'page_size' => '2',
            'cursor' => 'eyJ0IjoiMjAyNi0xMi0xNVQxMDo0MjoxN1oifQ==',
            'service' => 'getnative',
        ], $params);
    }

    public function testBadRequestCarriesServiceError(): void
    {
        $http = HttpScenario::of(new MockResponse(
            '{"error":"invalid_request","error_description":"start_date: must be RFC3339"}',
            ['http_code' => 400],
        ));
        $logger = new RecordingLogger();

        try {
            $http->queryClient(logger: $logger)->getEvents();
            self::fail('expected AuditQueryException');
        } catch (AuditQueryException $e) {
            self::assertSame(400, $e->httpStatus);
            self::assertSame('invalid_request', $e->errorCode);
            self::assertSame('start_date: must be RFC3339', $e->errorDescription);
            self::assertTrue($e->isClientError());
            self::assertFalse($e->isAuthError());
            self::assertStringContainsString('start_date: must be RFC3339', $e->getMessage());
        }

        self::assertTrue($logger->has('warning', 'audit query: request failed'));
    }

    public function testForbiddenIsAuthError(): void
    {
        $http = HttpScenario::of(HttpScenario::status(403));

        try {
            $http->queryClient()->getEvents();
            self::fail('expected AuditQueryException');
        } catch (AuditQueryException $e) {
            self::assertTrue($e->isAuthError());
            self::assertNull($e->errorCode);
        }
    }

    public function testServerErrorIsNotRetried(): void
    {
        $http = HttpScenario::of(HttpScenario::status(503), self::ok());

        try {
            $http->queryClient()->getEvents();
            self::fail('expected AuditQueryException');
        } catch (AuditQueryException $e) {
            self::assertSame(503, $e->httpStatus);
            self::assertFalse($e->isClientError());
        }

        self::assertCount(1, $http->requests);
    }

    public function testNetworkErrorIsNotRetried(): void
    {
        $http = HttpScenario::of(new MockResponse('', ['error' => 'connection refused']), self::ok());

        try {
            $http->queryClient()->getEvents();
            self::fail('expected AuditQueryException');
        } catch (AuditQueryException $e) {
            self::assertNull($e->httpStatus);
            self::assertStringContainsString('network error', $e->getMessage());
        }

        self::assertCount(1, $http->requests);
    }

    public function testNonJsonBodyIsInvalidResponse(): void
    {
        $http = HttpScenario::of(new MockResponse('<html>', ['http_code' => 200]));

        $this->expectException(AuditQueryException::class);
        $this->expectExceptionMessage('invalid response');

        $http->queryClient()->getEvents();
    }

    public function testTokenFailureSkipsRequest(): void
    {
        $http = HttpScenario::of(self::ok());

        try {
            $http->queryClient(FixedTokenProvider::failing(new \RuntimeException('auth down')))->getEvents();
            self::fail('expected AuditQueryException');
        } catch (AuditQueryException $e) {
            self::assertStringContainsString('token error: auth down', $e->getMessage());
        }

        self::assertCount(0, $http->requests);
    }
}
