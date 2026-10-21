<?php

namespace App\Modules\Documents\Application\Actions;

use App\Modules\Catalog\Contracts\CustomerDirectory;
use App\Modules\Catalog\Contracts\TaxCategoryRegistry;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;
use App\Modules\Documents\Application\Data\CreateDocumentData;
use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\CalculationFailed;
use App\Modules\Documents\Domain\Calculation\CalculationPolicy;
use App\Modules\Documents\Domain\Calculation\CalculationResult;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\DocumentTimeline;
use App\Modules\Documents\Domain\Services\TotalsCalculator;
use App\Modules\Platform\Contracts\AuditLogger;
use App\Modules\Tenancy\Contracts\OrganizationProfiles;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Support\Http\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a document in QUEUED state from client input.
 *
 * Totals are always computed here; the seller and buyer are snapshotted so later edits to
 * the organization or customer never alter an issued document. XML, validation, signing
 * and submission run asynchronously in later pipeline stages.
 */
final class CreateDocument
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly TotalsCalculator $calculator,
        private readonly TaxCategoryRegistry $taxCategories,
        private readonly CustomerDirectory $customers,
        private readonly OrganizationProfiles $organizations,
        private readonly DocumentTimeline $timeline,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ApiException */
    public function handle(CreateDocumentData $data): Document
    {
        $organizationId = $this->tenant->require();
        $errors = $this->checkTaxCategories($data);

        $buyer = $data->buyer;
        if ($data->customerId !== null) {
            $buyer = $this->customers->buyerSnapshot($data->customerId);
            if ($buyer === null) {
                $errors[] = $this->error('CUSTOMER_NOT_FOUND', 'customer_id', 'No customer with this id exists in your organization.');
            }
        }
        if ($data->kind === InvoiceKind::Standard && $buyer === null) {
            $errors[] = $this->error('BUYER_REQUIRED', 'customer', 'Standard (B2B) documents need buyer details.', 'Send customer or customer_id.');
        }

        $policy = CalculationPolicy::fromConfig();
        try {
            $result = $this->calculator->calculate($data->lines, $data->allowanceCharges, $policy, $data->prepaid);
        } catch (CalculationFailed $e) {
            array_push($errors, ...array_map(fn ($error) => [...$error, 'severity' => 'error', 'source' => 'internal'], $e->errors));
        }

        if ($errors !== []) {
            throw new ApiException('INVALID_INVOICE', 'Invoice validation failed.', 422, $errors);
        }

        $this->ensureUnique($data);

        try {
            return DB::transaction(fn () => $this->persist($organizationId, $data, $buyer, $result));
        } catch (QueryException $e) {
            throw $this->translateUniqueViolation($e) ?? $e;
        }
    }

    /** @param  array<string, mixed>|null  $buyer */
    private function persist(string $organizationId, CreateDocumentData $data, ?array $buyer, CalculationResult $result): Document
    {
        $totals = $result->totals;

        $document = new Document;
        $document->forceFill([
            'organization_id' => $organizationId,
            'customer_id' => $data->customerId,
            'document_type' => $data->type,
            'invoice_kind' => $data->kind,
            'number' => $data->number->value,
            'zatca_uuid' => (string) Str::uuid(),
            'issue_date' => $data->issueDate,
            'issue_time' => $data->issueTime,
            'supply_date' => $data->supplyDate,
            'currency' => $data->currency->value,
            'exchange_rate' => $data->exchangeRate?->__toString(),
            'total_line_extension' => (string) $totals->lineExtension,
            'total_allowances' => (string) $totals->allowances,
            'total_charges' => (string) $totals->charges,
            'total_excl_vat' => (string) $totals->taxExclusive,
            'total_vat' => (string) $totals->tax,
            'total_incl_vat' => (string) $totals->taxInclusive,
            'prepaid_amount' => (string) $totals->prepaid,
            'payable_amount' => (string) $totals->payable,
            'tax_breakdown' => array_map(fn (TaxSubtotal $subtotal) => $subtotal->toArray(), $result->taxSubtotals),
            'seller_snapshot' => $this->organizations->sellerSnapshot($organizationId),
            'buyer_snapshot' => $buyer,
            'payment' => $data->payment,
            'status' => DocumentStatus::Queued,
            'local_validation_status' => 'pending',
            'sdk_validation_status' => 'pending',
            'zatca_status' => 'not_submitted',
            'source' => $data->source,
            'environment' => $data->environment,
            'external_ref' => $data->externalRef,
            'auto_submit' => $data->autoSubmit,
            'metadata' => $data->metadata,
            'created_by' => $data->createdBy,
        ])->save();

        foreach ($result->lines as $line) {
            $document->lines()->create([
                'line_no' => $line->lineNo,
                'product_id' => $line->productId,
                'name' => $line->name,
                'name_ar' => $line->nameAr,
                'quantity' => (string) $line->quantity,
                'unit_code' => $line->unitCode,
                'unit_price' => (string) $line->unitPrice,
                'line_discount' => (string) $line->discount,
                'line_extension' => (string) $line->netAmount,
                'vat_category' => $line->vatCategory,
                'vat_rate' => (string) $line->vatRate,
                'vat_amount' => (string) $line->vatAmount,
                'line_total_incl_vat' => (string) $line->totalInclVat,
                'exemption_reason_code' => $line->exemptionReasonCode,
                'exemption_reason_text' => $line->exemptionReasonText,
            ]);
        }

        foreach ($result->allowanceCharges as $item) {
            $document->allowanceCharges()->create([
                'is_charge' => $item->isCharge,
                'reason' => $item->reason,
                'reason_code' => $item->reasonCode,
                'amount' => (string) $item->amount,
                'vat_category' => $item->vatCategory,
                'vat_rate' => (string) $item->vatRate,
                'vat_amount' => (string) $item->vatAmount,
            ]);
        }

        $this->timeline->record($document, 'created', null, DocumentStatus::Queued->value, [
            'source' => $data->source,
            'environment' => $data->environment,
            'calculation_policy' => $result->policy->toArray(),
        ]);
        $this->audit->record('document.created', 'document', $document->id, after: [
            'type' => $data->type->value,
            'kind' => $data->kind->value,
            'number' => $data->number->value,
            'total_incl_vat' => (string) $totals->taxInclusive,
            'environment' => $data->environment,
        ]);

        return $document;
    }

    /** @return list<array<string, string>> */
    private function checkTaxCategories(CreateDocumentData $data): array
    {
        $errors = [];
        $items = [
            ...array_map(fn (LineInput $line, int $i) => ["lines.{$i}", $line->vatCategory, $line->vatRate, $line->exemptionReasonCode ?? $line->exemptionReasonText], $data->lines, array_keys($data->lines)),
            ...array_map(fn (AllowanceChargeInput $item, int $i) => ["allowance_charges.{$i}", $item->vatCategory, $item->vatRate, null], $data->allowanceCharges, array_keys($data->allowanceCharges)),
        ];

        foreach ($items as [$field, $category, $rate, $exemptionReason]) {
            if (! $this->taxCategories->exists($category)) {
                $errors[] = $this->error('UNKNOWN_VAT_CATEGORY', "{$field}.vat_category", "Unknown VAT category '{$category}'.", 'Use one of: '.implode(', ', $this->taxCategories->codes()).'.');

                continue;
            }

            if ($this->taxCategories->requiresPositiveRate($category) !== $rate->isPositive()) {
                $errors[] = $this->requiresPositiveRateError($category, "{$field}.vat_rate");
            }

            $isLine = str_starts_with($field, 'lines.');
            if ($isLine && $this->taxCategories->requiresExemptionReason($category) && $exemptionReason === null) {
                $errors[] = $this->error('EXEMPTION_REASON_REQUIRED', "{$field}.exemption_reason_code", "VAT category {$category} needs an exemption reason code or text.");
            }
            if ($isLine && ! $this->taxCategories->requiresExemptionReason($category) && $exemptionReason !== null) {
                $errors[] = $this->error('EXEMPTION_REASON_NOT_ALLOWED', "{$field}.exemption_reason_code", "VAT category {$category} does not take an exemption reason.");
            }
        }

        return $errors;
    }

    /** @return array<string, string> */
    private function requiresPositiveRateError(string $category, string $field): array
    {
        return $this->taxCategories->requiresPositiveRate($category)
            ? $this->error('VAT_RATE_INVALID', $field, "VAT category {$category} needs a rate above zero.")
            : $this->error('VAT_RATE_INVALID', $field, "VAT category {$category} must use a 0% rate.");
    }

    /** Friendly pre-check; the unique indexes remain the real guarantee under concurrency. */
    private function ensureUnique(CreateDocumentData $data): void
    {
        $sameNumber = Document::query()
            ->where('document_type', $data->type)
            ->where('number', $data->number->value)
            ->exists();
        if ($sameNumber) {
            throw $this->duplicateNumber();
        }

        if ($data->externalRef !== null) {
            $sameReference = Document::query()
                ->where('document_type', $data->type)
                ->where('source', $data->source)
                ->where('external_ref', $data->externalRef)
                ->exists();
            if ($sameReference) {
                throw $this->duplicateReference();
            }
        }
    }

    private function translateUniqueViolation(QueryException $e): ?ApiException
    {
        if (($e->errorInfo[0] ?? null) !== '23505') {
            return null;
        }

        return match (true) {
            str_contains($e->getMessage(), 'documents_organization_id_document_type_number_unique') => $this->duplicateNumber(),
            str_contains($e->getMessage(), 'documents_external_ref_unique') => $this->duplicateReference(),
            default => null,
        };
    }

    private function duplicateNumber(): ApiException
    {
        return new ApiException('DUPLICATE_DOCUMENT_NUMBER', 'A document of this type with this number already exists.', 409);
    }

    private function duplicateReference(): ApiException
    {
        return new ApiException('DUPLICATE_EXTERNAL_REFERENCE', 'A document of this type already exists for this external reference.', 409);
    }

    /** @return array<string, string> */
    private function error(string $code, string $field, string $message, ?string $solution = null): array
    {
        return array_filter([
            'code' => $code,
            'field' => $field,
            'message' => $message,
            'severity' => 'error',
            'solution' => $solution,
            'source' => 'internal',
        ], fn ($value) => $value !== null);
    }
}
