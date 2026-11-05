<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk;

use Closure;
use FatooraBridge\Sdk\Data\InvoiceData;
use FatooraBridge\Sdk\Exceptions\FatooraBridgeException;
use FatooraBridge\Sdk\Exceptions\NetworkException;
use FatooraBridge\Sdk\Exceptions\RateLimitedException;
use FatooraBridge\Sdk\Exceptions\ServerException;
use FatooraBridge\Sdk\Resources\Documents;
use FatooraBridge\Sdk\Transport\CurlTransport;
use FatooraBridge\Sdk\Transport\Response;
use FatooraBridge\Sdk\Transport\Transport;
use InvalidArgumentException;

/**
 * FatooraBridge API client.
 *
 *     $fatoora = new Client(apiKey: getenv('FATOORABRIDGE_API_KEY'), baseUrl: 'https://…');
 *     $invoice = $fatoora->invoices()->create(InvoiceData::simplified('INV-1001')->…, idempotencyKey: 'order-1001');
 *
 * Retries happen only on network errors, 429 and 5xx, and only for GET requests or requests
 * that carry an idempotency key (every create sends one), so a retry can never issue twice.
 */
final class Client
{
    public const VERSION = '0.1.0';

    private readonly Transport $transport;

    /** @var (Closure(array<string, mixed>): void)|null */
    private ?Closure $logger = null;

    /** @var (Closure(int): void) */
    private Closure $sleep;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        ?Transport $transport = null,
        private readonly float $timeout = 30.0,
        private readonly int $maxRetries = 2,
        private readonly ?string $language = null,
    ) {
        if ($apiKey === '') {
            throw new InvalidArgumentException('An API key is required.');
        }
        if (! preg_match('#^https://#', $baseUrl) && ! preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?(/|$)#', $baseUrl)) {
            throw new InvalidArgumentException('The base URL must use HTTPS (plain HTTP is accepted for localhost only).');
        }
        $this->transport = $transport ?? new CurlTransport;
        $this->sleep = static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    public function invoices(): Documents
    {
        return new Documents($this, 'invoices');
    }

    public function creditNotes(): Documents
    {
        return new Documents($this, 'credit-notes');
    }

    public function debitNotes(): Documents
    {
        return new Documents($this, 'debit-notes');
    }

    /** Connection test: organization, environment (test/live) and scopes of the key. */
    public function ping(): array
    {
        return $this->request('GET', '/api/v1/ping')['data'] ?? [];
    }

    /**
     * Dry run: full local validation of an invoice body without storing or sending anything.
     *
     * @param  InvoiceData|array<string, mixed>  $invoice
     * @return array<string, mixed> {valid, statuses, errors, warnings, layers}
     */
    public function validate(InvoiceData|array $invoice, bool $withOfficialSdk = false): array
    {
        $body = $invoice instanceof InvoiceData ? $invoice->toArray() : $invoice;

        return $this->request('POST', '/api/v1/validate'.($withOfficialSdk ? '?sdk=1' : ''), $body)['data'] ?? [];
    }

    /** Receives one entry per HTTP attempt: method, path, status, request_id, attempt, ms. Never the key or bodies. */
    public function onRequest(Closure $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /** @internal Replaces the wait between retries (tests). */
    public function setSleeper(Closure $sleep): self
    {
        $this->sleep = $sleep;

        return $this;
    }

    /**
     * Sends a JSON request and returns the decoded envelope.
     *
     * @internal Used by the resources.
     *
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        return $this->send($method, $path, $body, $idempotencyKey, 'application/json')->json();
    }

    /**
     * Sends a request and returns the raw response (files).
     *
     * @internal Used by the resources.
     *
     * @param  array<string, mixed>|null  $body
     */
    public function send(string $method, string $path, ?array $body, ?string $idempotencyKey, string $accept): Response
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => $accept,
            'User-Agent' => 'fatoorabridge-php/'.self::VERSION.' PHP/'.PHP_VERSION,
        ];
        if ($this->language !== null) {
            $headers['Accept-Language'] = $this->language;
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($method !== 'GET') {
            $headers['Idempotency-Key'] = $idempotencyKey ?? self::uuid();
        }
        $payload = $body === null ? null : (string) json_encode((object) $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $url = rtrim($this->baseUrl, '/').$path;

        for ($attempt = 1; ; $attempt++) {
            $started = hrtime(true);
            try {
                $response = $this->transport->send($method, $url, $headers, $payload, $this->timeout);
                $error = $response->successful() ? null : FatooraBridgeException::fromResponse($response);
            } catch (NetworkException $e) {
                $response = null;
                $error = $e;
            }
            $this->log($method, $path, $response, $attempt, $started);

            if ($error === null) {
                return $response;
            }
            // GETs are safe; other methods carry an idempotency key, so the server answers a resent request from its cache.
            $retryable = $error instanceof NetworkException || $error instanceof RateLimitedException || $error instanceof ServerException
                || $error->errorCode === 'IDEMPOTENCY_IN_PROGRESS';
            if (! $retryable || $attempt > $this->maxRetries) {
                throw $error;
            }
            ($this->sleep)($this->backoff($attempt, $error));
        }
    }

    private function backoff(int $attempt, FatooraBridgeException $error): int
    {
        if ($error instanceof RateLimitedException && $error->retryAfter !== null) {
            return min($error->retryAfter, 60) * 1000;
        }

        return (int) (min(8000, 250 * (2 ** ($attempt - 1))) * (0.8 + mt_rand() / mt_getrandmax() * 0.4));
    }

    private function log(string $method, string $path, ?Response $response, int $attempt, int|float $started): void
    {
        if ($this->logger === null) {
            return;
        }
        ($this->logger)([
            'method' => $method,
            'path' => (string) parse_url($path, PHP_URL_PATH),
            'status' => $response?->status ?? 0,
            'request_id' => $response?->json()['request_id'] ?? null,
            'attempt' => $attempt,
            'ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
