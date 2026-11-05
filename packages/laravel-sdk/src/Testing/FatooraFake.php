<?php

declare(strict_types=1);

namespace FatooraBridge\Laravel\Testing;

use Closure;
use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Transport\FakeTransport;
use FatooraBridge\Sdk\Transport\Response;
use PHPUnit\Framework\Assert;

/**
 * Test double behind Fatoora::fake(): a real Client on an in-memory transport, plus
 * assertions on what the application sent.
 */
final class FatooraFake
{
    private readonly FakeTransport $transport;

    private readonly Client $client;

    public function __construct()
    {
        $this->transport = new FakeTransport;
        $this->client = new Client('fb_test_fake', 'https://fatoorabridge.test', $this->transport, maxRetries: 0);
    }

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * Answers matching requests with a custom response, e.g. a validation error:
     *     $fake->respond('POST /api/v1/invoices', 422, ['success' => false, 'error' => [...]]);
     *
     * @param  array<string, mixed>  $body
     */
    public function respond(string $pattern, int $status, array $body): self
    {
        $this->transport->route($pattern, new Response($status, [], (string) json_encode($body)));

        return $this;
    }

    /** @param  (Closure(array<string, mixed>): bool)|null  $matches */
    public function assertInvoiceCreated(?Closure $matches = null): self
    {
        return $this->assertCreated('invoices', 'invoice', $matches);
    }

    /** @param  (Closure(array<string, mixed>): bool)|null  $matches */
    public function assertCreditNoteCreated(?Closure $matches = null): self
    {
        return $this->assertCreated('credit-notes', 'credit note', $matches);
    }

    /** @param  (Closure(array<string, mixed>): bool)|null  $matches */
    public function assertDebitNoteCreated(?Closure $matches = null): self
    {
        return $this->assertCreated('debit-notes', 'debit note', $matches);
    }

    public function assertNothingCreated(): self
    {
        Assert::assertSame([], $this->created(null), 'Documents were created.');

        return $this;
    }

    public function assertCreatedCount(int $count): self
    {
        Assert::assertCount($count, $this->created(null));

        return $this;
    }

    /** @return list<array{method: string, url: string, path: string, headers: array<string, string>, body: array<string, mixed>|null}> */
    public function requests(): array
    {
        return $this->transport->requests;
    }

    private function assertCreated(string $path, string $label, ?Closure $matches): self
    {
        $bodies = array_map(fn (array $request) => $request['body'] ?? [], $this->created($path));
        $found = array_filter($bodies, fn (array $body) => $matches === null || $matches($body));
        Assert::assertNotEmpty($found, "No matching {$label} was created.");

        return $this;
    }

    /** @return list<array<string, mixed>> */
    private function created(?string $path): array
    {
        return array_values(array_filter(
            $this->transport->requests,
            fn (array $request) => $request['method'] === 'POST'
                && preg_match('#^/api/v1/'.($path === null ? '(invoices|credit-notes|debit-notes)' : preg_quote($path, '#')).'$#', $request['path']) === 1,
        ));
    }
}
