<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Resources;

use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Data\Document;
use FatooraBridge\Sdk\Data\InvoiceData;
use FatooraBridge\Sdk\Data\Page;
use FatooraBridge\Sdk\Exceptions\FatooraBridgeException;

/**
 * /api/v1/invoices, /credit-notes or /debit-notes: one resource class, one path each.
 */
final class Documents
{
    public function __construct(
        private readonly Client $client,
        private readonly string $path,
    ) {}

    /**
     * Creates the document; processing (validation, stamp, QR, ZATCA) continues in the
     * background, so the returned status is usually QUEUED. Use the same idempotency key
     * when retrying the same document (e.g. "order-1001").
     *
     * @param  InvoiceData|array<string, mixed>  $data
     */
    public function create(InvoiceData|array $data, ?string $idempotencyKey = null): Document
    {
        $body = $data instanceof InvoiceData ? $data->toArray() : $data;

        return Document::fromArray($this->client->request('POST', $this->base(), $body, $idempotencyKey)['data']);
    }

    public function get(string $id): Document
    {
        return Document::fromArray($this->client->request('GET', $this->base($id))['data']);
    }

    /** The document created earlier with this external reference, or null. */
    public function findByExternalRef(string $externalRef): ?Document
    {
        return $this->list(['external_ref' => $externalRef], limit: 1)->items[0] ?? null;
    }

    /**
     * @param  array{status?: string, kind?: string, environment?: string, number?: string, external_ref?: string, from?: string, to?: string}  $filter
     * @return Page<Document>
     */
    public function list(array $filter = [], int $limit = 25, ?string $cursor = null, ?string $sort = null): Page
    {
        $query = http_build_query(array_filter(['filter' => $filter ?: null, 'limit' => $limit, 'cursor' => $cursor, 'sort' => $sort], fn ($value) => $value !== null));
        $response = $this->client->request('GET', $this->base().'?'.$query);

        return new Page(
            array_map(fn (array $item) => Document::fromArray($item), $response['data'] ?? []),
            $response['meta']['next_cursor'] ?? null,
            $response['meta']['prev_cursor'] ?? null,
        );
    }

    /** Polls until processing stops (accepted, or waiting for action) or the timeout passes. */
    public function waitUntilFinal(string $id, int $timeoutSeconds = 60, int $intervalSeconds = 3): Document
    {
        $deadline = time() + $timeoutSeconds;
        do {
            $document = $this->get($id);
            if ($document->isFinal() || time() >= $deadline) {
                return $document;
            }
            sleep($intervalSeconds);
        } while (true);
    }

    /** @return list<array<string, mixed>> Ordered technical events. */
    public function timeline(string $id): array
    {
        return $this->client->request('GET', $this->base($id, 'timeline'))['data'] ?? [];
    }

    /** @return array<string, mixed> Latest result per validation layer, with issues and fixes. */
    public function validation(string $id): array
    {
        return $this->client->request('GET', $this->base($id, 'validation'))['data'] ?? [];
    }

    /** @return array<string, mixed> Submission state and every attempt with ZATCA's messages. */
    public function submission(string $id): array
    {
        return $this->client->request('GET', $this->base($id, 'submission'))['data'] ?? [];
    }

    /** Submits a signed document created with withoutAutoSubmit(). */
    public function submit(string $id): array
    {
        return $this->client->request('POST', $this->base($id, 'submit'), [], "submit:{$id}")['data'] ?? [];
    }

    /** Starts a new submission round for a FAILED document. */
    public function retry(string $id): array
    {
        return $this->client->request('POST', $this->base($id, 'retry'), [], null)['data'] ?? [];
    }

    /** @return array{qr: string, profile: string, tags: array<string, string|null>} Base64 TLV and decoded tags. */
    public function qr(string $id): array
    {
        return $this->client->request('GET', $this->base($id, 'qr'))['data'] ?? [];
    }

    public function qrSvg(string $id): string
    {
        return $this->file($id, 'qr.svg', 'image/svg+xml');
    }

    /** The cleared XML once ZATCA cleared the document, else the signed XML ($signed forces the latter). */
    public function xml(string $id, bool $signed = false): string
    {
        return $this->file($id, 'xml'.($signed ? '?variant=signed' : ''), 'application/xml');
    }

    /** Bilingual (Arabic/English) PDF. */
    public function pdf(string $id): string
    {
        return $this->file($id, 'pdf', 'application/pdf');
    }

    private function file(string $id, string $file, string $accept): string
    {
        return $this->client->send('GET', $this->base($id, $file), null, null, $accept)->body;
    }

    private function base(?string $id = null, ?string $suffix = null): string
    {
        $path = '/api/v1/'.$this->path;
        if ($id !== null) {
            if (preg_match('/^[0-9a-fA-F-]{36}$/', $id) !== 1) {
                throw new FatooraBridgeException("'{$id}' is not a document id.", 0, 'INVALID_ID');
            }
            $path .= '/'.$id;
        }

        return $suffix === null ? $path : $path.'/'.$suffix;
    }
}
