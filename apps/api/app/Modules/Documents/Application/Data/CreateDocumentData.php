<?php

namespace App\Modules\Documents\Application\Data;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\ValueObjects\CurrencyCode;
use App\Modules\Documents\Domain\ValueObjects\DocumentNumber;
use Brick\Math\BigDecimal;

final readonly class CreateDocumentData
{
    /**
     * @param  array<string, mixed>|null  $buyer  inline buyer in Party array shape
     * @param  list<LineInput>  $lines
     * @param  list<AllowanceChargeInput>  $allowanceCharges
     * @param  array<string, mixed>|null  $payment
     * @param  array<string, mixed>|null  $metadata
     * @param  list<array{referenced_document_id: ?string, number: string, issue_date: ?string, reason: ?string, reason_code: ?string}>  $billingReferences  the invoice a credit or debit note corrects
     */
    public function __construct(
        public DocumentType $type,
        public InvoiceKind $kind,
        public DocumentNumber $number,
        public string $issueDate,
        public string $issueTime,
        public CurrencyCode $currency,
        public array $lines,
        public string $source,
        public string $environment,
        public array $allowanceCharges = [],
        public ?string $supplyDate = null,
        public ?BigDecimal $exchangeRate = null,
        public ?string $customerId = null,
        public ?array $buyer = null,
        public ?BigDecimal $prepaid = null,
        public ?array $payment = null,
        public ?string $externalRef = null,
        public bool $autoSubmit = true,
        public ?array $metadata = null,
        public ?string $createdBy = null,
        public array $billingReferences = [],
    ) {}
}
