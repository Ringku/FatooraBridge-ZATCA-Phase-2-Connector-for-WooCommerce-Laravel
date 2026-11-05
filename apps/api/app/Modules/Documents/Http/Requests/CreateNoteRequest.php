<?php

namespace App\Modules\Documents\Http\Requests;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\Documents\Application\Data\CreateDocumentData;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Support\Http\ApiException;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/credit-notes and /api/v1/debit-notes: the invoice body plus the invoice being
 * corrected and the reason (XML Std v1.2 BR-KSA-56, BR-KSA-17).
 *
 * With original_invoice_id the original is an invoice issued here: its number, issue date and
 * kind are taken from it, and its buyer is used when the note names none. original_invoice
 * (number + issue date) covers invoices issued before the merchant joined; then kind is required.
 */
class CreateNoteRequest extends CreateInvoiceRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'kind' => ['required_without:original_invoice_id', 'nullable', Rule::enum(InvoiceKind::class)],
            'original_invoice_id' => ['nullable', 'uuid', 'required_without:original_invoice', 'prohibits:original_invoice'],
            'original_invoice' => ['nullable', 'array'],
            'original_invoice.number' => ['required_with:original_invoice', 'string', 'max:64'],
            'original_invoice.issue_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000'],
            'reason_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function documentType(): DocumentType
    {
        return DocumentType::from((string) ($this->route()?->defaults['document_type'] ?? ''));
    }

    public function toData(): CreateDocumentData
    {
        $original = $this->filled('original_invoice_id') ? $this->originalInvoice() : null;
        if ($original !== null && $this->filled('kind') && $this->input('kind') !== $original->invoice_kind->value) {
            throw $this->invalid('ORIGINAL_INVOICE_KIND_MISMATCH', 'kind', 'A note has the same kind (standard or simplified) as the invoice it corrects.', 'Omit kind, or use the kind of the original invoice.');
        }

        // The parent builds everything else from the same body; kind is fixed first.
        $this->merge(['kind' => $original?->invoice_kind->value ?? $this->input('kind')]);
        $data = parent::toData();

        $usesOriginalBuyer = $original !== null && ! $this->filled('customer') && ! $this->filled('customer_id');

        return new CreateDocumentData(...[
            ...get_object_vars($data),
            'type' => $this->documentType(),
            'buyer' => $usesOriginalBuyer ? $original->buyer_snapshot : $data->buyer,
            'customerId' => $usesOriginalBuyer ? $original->customer_id : $data->customerId,
            'billingReferences' => [[
                'referenced_document_id' => $original?->id,
                'number' => $original?->number ?? (string) $this->input('original_invoice.number'),
                'issue_date' => $original?->issue_date->format('Y-m-d') ?? $this->input('original_invoice.issue_date'),
                'reason' => (string) $this->input('reason'),
                'reason_code' => $this->input('reason_code'),
            ]],
        ]);
    }

    /** An invoice of this organization and environment that was actually issued. */
    private function originalInvoice(): Document
    {
        $principal = $this->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);
        $original = Document::query()
            ->where('document_type', DocumentType::Invoice)
            ->where('environment', $principal instanceof ApiKeyPrincipal ? $principal->environment : 'test')
            ->find($this->input('original_invoice_id'));

        if ($original === null) {
            throw $this->invalid('ORIGINAL_INVOICE_NOT_FOUND', 'original_invoice_id', 'No invoice with this id exists in this environment of your organization.');
        }
        if (in_array($original->status, [DocumentStatus::Draft, DocumentStatus::Queued, DocumentStatus::ValidationFailed, DocumentStatus::Rejected, DocumentStatus::Cancelled], true)) {
            throw $this->invalid('ORIGINAL_INVOICE_NOT_ISSUED', 'original_invoice_id', "The original invoice has status {$original->status->value}; only signed invoices can be corrected with a note.", 'Fix or reissue the invoice instead.');
        }

        return $original;
    }

    private function invalid(string $code, string $field, string $message, ?string $solution = null): ApiException
    {
        return new ApiException('INVALID_INVOICE', 'Invoice validation failed.', 422, [array_filter([
            'code' => $code,
            'field' => $field,
            'message' => $message,
            'severity' => 'error',
            'solution' => $solution,
            'source' => 'internal',
        ], fn ($value) => $value !== null)]);
    }
}
