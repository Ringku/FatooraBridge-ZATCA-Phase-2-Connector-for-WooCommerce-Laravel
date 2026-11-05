<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Data;

use FatooraBridge\Sdk\Exceptions\FatooraBridgeException;

/**
 * An invoice, credit note or debit note as returned by the API. Local validation, the
 * official ZATCA SDK and ZATCA's answer stay three separate statuses.
 */
final readonly class Document
{
    /** Accepted by ZATCA. */
    public const ACCEPTED = ['REPORTED', 'REPORTED_WITH_WARNINGS', 'CLEARED', 'CLEARED_WITH_WARNINGS'];

    /** No further change without action. */
    public const FINAL = [...self::ACCEPTED, 'VALIDATION_FAILED', 'REJECTED', 'FAILED', 'CANCELLED'];

    /**
     * @param  array{local_validation?: string, sdk_validation?: string, zatca?: string}  $statuses
     * @param  array<string, string>  $totals
     * @param  list<array<string, mixed>>  $billingReferences
     * @param  array<string, mixed>  $raw  Full API payload.
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $kind,
        public ?string $number,
        public string $status,
        public array $statuses,
        public ?string $environment,
        public ?string $issueDate,
        public ?string $uuid,
        public array $totals,
        public array $billingReferences,
        public ?string $externalRef,
        public array $raw,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        if (! isset($data['id'])) {
            throw new FatooraBridgeException('The API answered without a document.', 0, 'UNEXPECTED_RESPONSE');
        }

        return new self(
            id: (string) $data['id'],
            type: (string) ($data['type'] ?? 'invoice'),
            kind: (string) ($data['kind'] ?? ''),
            number: isset($data['number']) ? (string) $data['number'] : null,
            status: (string) ($data['status'] ?? ''),
            statuses: is_array($data['statuses'] ?? null) ? $data['statuses'] : [],
            environment: isset($data['environment']) ? (string) $data['environment'] : null,
            issueDate: isset($data['issue_date']) ? (string) $data['issue_date'] : null,
            uuid: isset($data['uuid']) ? (string) $data['uuid'] : null,
            totals: is_array($data['totals'] ?? null) ? $data['totals'] : [],
            billingReferences: is_array($data['billing_references'] ?? null) ? $data['billing_references'] : [],
            externalRef: isset($data['external_ref']) ? (string) $data['external_ref'] : null,
            raw: $data,
        );
    }

    /** ZATCA reported or cleared the document (possibly with warnings). */
    public function isAccepted(): bool
    {
        return in_array($this->status, self::ACCEPTED, true);
    }

    /** Processing has stopped: accepted, or waiting for someone to act. */
    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }

    /** Total including VAT, as a decimal string. */
    public function totalInclVat(): ?string
    {
        return $this->totals['tax_inclusive'] ?? null;
    }
}
