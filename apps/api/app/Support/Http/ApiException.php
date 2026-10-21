<?php

namespace App\Support\Http;

use RuntimeException;

/**
 * An expected, client-facing failure rendered in the standard error envelope
 * (docs/architecture/04-api-specification.md §4).
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<int, array<string, mixed>>  $details
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('NOT_FOUND', 'The requested resource was not found.', 404);
    }
}
