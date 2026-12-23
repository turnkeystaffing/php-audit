<?php

declare(strict_types=1);

namespace Turnkey\AuditClient\Exception;

/**
 * Reading events from the audit service failed. Queries are never retried.
 *
 * httpStatus is set when the service answered with a non-200 status; errorCode and
 * errorDescription carry the service's {"error", "error_description"} body when present
 * (e.g. "invalid_request" with the validation message).
 */
final class AuditQueryException extends AuditException
{
    private function __construct(
        string $message,
        public readonly int|null $httpStatus = null,
        public readonly string|null $errorCode = null,
        public readonly string|null $errorDescription = null,
        \Throwable|null $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function network(\Throwable $previous): self
    {
        return new self('audit query: network error: ' . $previous->getMessage(), previous: $previous);
    }

    public static function status(int $status, string|null $errorCode = null, string|null $errorDescription = null): self
    {
        $message = sprintf('audit query: request failed with status %d', $status);
        if ($errorCode !== null) {
            $message .= ': ' . $errorCode;
        }
        if ($errorDescription !== null && $errorDescription !== '') {
            $message .= ' (' . $errorDescription . ')';
        }

        return new self($message, $status, $errorCode, $errorDescription);
    }

    public static function tokenUnavailable(\Throwable $previous): self
    {
        return new self('audit query: token error: ' . $previous->getMessage(), previous: $previous);
    }

    public static function invalidResponse(string $reason, \Throwable|null $previous = null): self
    {
        return new self('audit query: invalid response: ' . $reason, previous: $previous);
    }

    /** The service rejected the request (4xx), e.g. invalid filters or cursor. */
    public function isClientError(): bool
    {
        return $this->httpStatus !== null && $this->httpStatus >= 400 && $this->httpStatus < 500;
    }

    /** 401/403: the token is invalid or lacks the aud:logs:read scope. */
    public function isAuthError(): bool
    {
        return $this->httpStatus === 401 || $this->httpStatus === 403;
    }
}
