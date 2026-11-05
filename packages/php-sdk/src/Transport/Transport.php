<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Transport;

use FatooraBridge\Sdk\Exceptions\NetworkException;

/**
 * Sends one HTTP request. Retries, authentication and error handling live in the client,
 * so any transport (cURL, a PSR-18 client, a fake) behaves the same.
 */
interface Transport
{
    /**
     * @param  array<string, string>  $headers
     *
     * @throws NetworkException when no HTTP response was received
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response;
}
