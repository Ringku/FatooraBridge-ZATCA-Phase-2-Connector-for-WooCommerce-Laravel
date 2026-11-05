<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Transport;

/**
 * An HTTP response as the client needs it. Header names are lower-case.
 */
final readonly class Response
{
    /** @param  array<string, string>  $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
