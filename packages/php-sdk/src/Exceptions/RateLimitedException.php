<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * Too many requests (429). retryAfter is the server's Retry-After in seconds, when sent.
 */
class RateLimitedException extends FatooraBridgeException
{
    /** @param  list<array<string, mixed>>  $details */
    public function __construct(
        string $message,
        int $status = 429,
        string $errorCode = 'RATE_LIMITED',
        array $details = [],
        ?string $requestId = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status, $errorCode, $details, $requestId);
    }
}
