<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Transport;

use Closure;
use FatooraBridge\Sdk\Exceptions\NetworkException;

/**
 * In-memory transport for tests: records every request and answers from queued or routed
 * responses. Unmatched requests get a plausible 2xx answer so application code keeps working.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, path: string, headers: array<string, string>, body: array<string, mixed>|null}> */
    public array $requests = [];

    /** @var list<Response|NetworkException> */
    private array $queue = [];

    /** @var list<array{pattern: string, response: Closure|Response}> */
    private array $routes = [];

    private int $sequence = 0;

    /** Next request gets this response (FIFO). */
    public function push(int $status, array $body = [], array $headers = []): self
    {
        $this->queue[] = new Response($status, array_change_key_case($headers), (string) json_encode($body));

        return $this;
    }

    /** Next request fails without a response. */
    public function pushNetworkError(string $message = 'Connection refused'): self
    {
        $this->queue[] = new NetworkException($message);

        return $this;
    }

    /**
     * Answers matching requests ("POST /api/v1/invoices", "GET /api/v1/invoices/*").
     *
     * @param  Closure(array<string, mixed>): Response|Response  $response
     */
    public function route(string $pattern, Closure|Response $response): self
    {
        $this->routes[] = ['pattern' => $pattern, 'response' => $response];

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        $request = [
            'method' => $method,
            'url' => $url,
            'path' => $path.($query ? "?{$query}" : ''),
            'headers' => $headers,
            'body' => $body === null ? null : json_decode($body, true),
        ];
        $this->requests[] = $request;

        if ($this->queue !== []) {
            $next = array_shift($this->queue);
            if ($next instanceof NetworkException) {
                throw $next;
            }

            return $next;
        }

        foreach ($this->routes as $route) {
            if (fnmatch($route['pattern'], "{$method} {$path}")) {
                return $route['response'] instanceof Closure ? ($route['response'])($request) : $route['response'];
            }
        }

        return $this->defaultResponse($method, $path, $request['body']);
    }

    /** @param  array<string, mixed>|null  $body */
    private function defaultResponse(string $method, string $path, ?array $body): Response
    {
        if ($method === 'POST' && preg_match('#^/api/v1/(invoices|credit-notes|debit-notes)$#', $path, $m) === 1) {
            $type = ['invoices' => 'invoice', 'credit-notes' => 'credit_note', 'debit-notes' => 'debit_note'][$m[1]];
            $id = sprintf('00000000-0000-4000-8000-%012d', ++$this->sequence);

            return new Response(202, [], (string) json_encode(['success' => true, 'data' => [
                'id' => $id,
                'type' => $type,
                'kind' => $body['kind'] ?? 'simplified',
                'number' => $body['number'] ?? null,
                'status' => 'QUEUED',
                'environment' => 'test',
            ]]));
        }
        if ($method === 'GET' && preg_match('#^/api/v1/(invoices|credit-notes|debit-notes)/([0-9a-fA-F-]{36})$#', $path, $m) === 1) {
            $type = ['invoices' => 'invoice', 'credit-notes' => 'credit_note', 'debit-notes' => 'debit_note'][$m[1]];

            return new Response(200, [], (string) json_encode(['success' => true, 'data' => ['id' => $m[2], 'type' => $type, 'status' => 'QUEUED', 'environment' => 'test']]));
        }
        if ($method === 'GET' && str_ends_with($path, '/ping')) {
            return new Response(200, [], (string) json_encode(['success' => true, 'data' => ['environment' => 'test', 'scopes' => []]]));
        }

        return new Response(200, [], (string) json_encode(['success' => true, 'data' => []]));
    }
}
