<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Http;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Turnkey\AuditClient\Config\HttpConfig;
use Turnkey\AuditClient\Exception\AuditQueryException;
use Turnkey\AuditClient\Query\AuditEventCollection;
use Turnkey\AuditClient\Query\AuditEventQuery;
use Turnkey\AuthClient\TokenProviderInterface;

/**
 * Reads events from the audit service: GET {baseUrl}/api/v1/events.
 *
 *  - requires the aud:logs:read scope for the client's OAuth credentials;
 *  - every request is filtered by the configured service name (HttpConfig::serviceName);
 *    it is not part of AuditEventQuery and cannot be changed per query;
 *  - one request per call, no retries: every failure is an AuditQueryException;
 *  - redirects are never followed (prevents token leakage / SSRF).
 */
final readonly class AuditQueryClient
{
    private const int MAX_RESPONSE_BYTES = 33_554_432;

    public function __construct(
        private HttpConfig $config,
        private TokenProviderInterface $tokenProvider,
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private float $timeoutSeconds = 10.0,
    ) {
    }

    /**
     * Returns one page of events, newest first. Next page: $query->withCursor($collection->nextCursor);
     * previous page: $query->withCursor($collection->previousCursor).
     *
     * @throws AuditQueryException
     */
    public function getEvents(AuditEventQuery $query = new AuditEventQuery()): AuditEventCollection
    {
        try {
            $token = $this->tokenProvider->getToken();
        } catch (\Throwable $e) {
            throw $this->fail(AuditQueryException::tokenUnavailable($e));
        }

        try {
            $response = $this->httpClient->request('GET', $this->config->eventUrl(), [
                'query' => [...$query->toQueryParams(), 'service' => $this->config->serviceName],
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . $token,
                ],
                'timeout' => $this->timeoutSeconds,
                'max_duration' => $this->timeoutSeconds,
                'max_redirects' => 0,
            ]);

            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw $this->fail(AuditQueryException::network($e));
        }

        if ($status !== 200) {
            $error = $this->decode($content);

            throw $this->fail(AuditQueryException::status(
                $status,
                is_string($error['error'] ?? null) ? $error['error'] : null,
                is_string($error['error_description'] ?? null) ? $error['error_description'] : null,
            ));
        }

        if (strlen($content) > self::MAX_RESPONSE_BYTES) {
            throw $this->fail(AuditQueryException::invalidResponse('response body is too large'));
        }

        $data = $this->decode($content);
        if ($data === null) {
            throw $this->fail(AuditQueryException::invalidResponse('body is not a JSON object'));
        }

        try {
            return QueryEventMapper::toCollection($data);
        } catch (AuditQueryException $e) {
            throw $this->fail($e);
        }
    }

    /**
     * @return array<mixed>|null null when the body is empty or not a JSON object
     */
    private function decode(string $content): array|null
    {
        if ($content === '' || strlen($content) > self::MAX_RESPONSE_BYTES) {
            return null;
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    private function fail(AuditQueryException $e): AuditQueryException
    {
        $this->logger->warning('audit query: request failed', [
            'status' => $e->httpStatus,
            'error' => $e->getMessage(),
        ]);

        return $e;
    }
}
