<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Transport;

use FatooraBridge\Sdk\Exceptions\NetworkException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Any PSR-18 client (Guzzle, Symfony HttpClient, ...). Configure timeouts and redirects on
 * the client itself; redirects should stay disabled so the API key is never forwarded.
 */
final class Psr18Transport implements Transport
{
    public function __construct(
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {}

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $request = $this->requests->createRequest($method, $url);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== null) {
            $request = $request->withBody($this->streams->createStream($body));
        }

        try {
            $response = $this->client->sendRequest($request);
        } catch (NetworkExceptionInterface $e) {
            throw new NetworkException('Could not reach the FatooraBridge API: '.$e->getMessage(), 0, $e);
        } catch (ClientExceptionInterface $e) {
            throw new NetworkException('The HTTP client failed: '.$e->getMessage(), 0, $e);
        }

        $responseHeaders = [];
        foreach ($response->getHeaders() as $name => $values) {
            $responseHeaders[strtolower((string) $name)] = implode(', ', $values);
        }

        return new Response($response->getStatusCode(), $responseHeaders, (string) $response->getBody());
    }
}
