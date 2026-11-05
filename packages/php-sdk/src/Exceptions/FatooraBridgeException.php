<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

use FatooraBridge\Sdk\Transport\Response;
use RuntimeException;
use Throwable;

/**
 * An API error: ZATCA-independent failures of the FatooraBridge API, with the error code,
 * per-field details and the request id to quote to support.
 */
class FatooraBridgeException extends RuntimeException
{
    /** @param  list<array<string, mixed>>  $details */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $errorCode = 'ERROR',
        public readonly array $details = [],
        public readonly ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    /** The matching exception for an error response. */
    public static function fromResponse(Response $response): self
    {
        $json = $response->json();
        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $message = (string) ($error['message'] ?? "The FatooraBridge API answered HTTP {$response->status}.");
        $code = (string) ($error['code'] ?? "HTTP_{$response->status}");
        $details = is_array($error['details'] ?? null) ? array_values($error['details']) : [];
        $requestId = isset($json['request_id']) ? (string) $json['request_id'] : null;

        return match (true) {
            $response->status === 401 => new AuthenticationException($message, 401, $code, $details, $requestId),
            $response->status === 403 => new AuthorizationException($message, 403, $code, $details, $requestId),
            $response->status === 404 => new NotFoundException($message, 404, $code, $details, $requestId),
            $response->status === 409 => new ConflictException($message, 409, $code, $details, $requestId),
            $response->status === 422 => new ValidationException($message, 422, $code, $details, $requestId),
            $response->status === 429 => new RateLimitedException($message, 429, $code, $details, $requestId, retryAfter: self::seconds($response->header('retry-after'))),
            $response->status >= 500 => new ServerException($message, $response->status, $code, $details, $requestId),
            default => new self($message, $response->status, $code, $details, $requestId),
        };
    }

    private static function seconds(?string $value): ?int
    {
        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }
}
