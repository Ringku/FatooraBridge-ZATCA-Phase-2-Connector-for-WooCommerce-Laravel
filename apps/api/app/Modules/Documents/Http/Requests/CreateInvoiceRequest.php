<?php

namespace App\Modules\Documents\Http\Requests;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\Documents\Application\Data\CreateDocumentData;
use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\ValueObjects\CurrencyCode;
use App\Modules\Documents\Domain\ValueObjects\DocumentNumber;
use App\Modules\Documents\Domain\ValueObjects\VatNumber;
use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Support\Math\Decimal;
use App\Support\Validation\DecimalString;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Application-level validation for POST /api/v1/invoices (validation layer 1). Business
 * rules that need data (VAT categories, customers, totals) run in CreateDocument.
 */
class CreateInvoiceRequest extends FormRequest
{
    private const MAX_QUANTITY_SCALE = 6;

    private const MAX_PRICE_SCALE = 6;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $amountScale = (int) config('fatoora.calculation.scale');

        return [
            'number' => ['required', 'string', 'regex:'.DocumentNumber::PATTERN],
            'kind' => ['required', Rule::enum(InvoiceKind::class)],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'issue_time' => ['required', 'date_format:H:i:s'],
            'supply_date' => ['nullable', 'date_format:Y-m-d'],
            'currency' => ['required', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'exchange_rate' => [
                Rule::requiredIf(fn () => strtoupper((string) $this->input('currency')) !== CurrencyCode::SAR),
                'nullable', new DecimalString(10, '0', minExclusive: true),
            ],

            'customer_id' => ['nullable', 'uuid', 'prohibits:customer'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['required_with:customer', 'string', 'max:255'],
            'customer.name_ar' => ['nullable', 'string', 'max:255'],
            'customer.vat_number' => ['nullable', 'string', $this->vatNumberRule()],
            'customer.other_id' => ['nullable', 'string', 'max:64'],
            'customer.other_id_scheme' => ['nullable', 'string', 'max:16', 'required_with:customer.other_id'],
            'customer.address' => ['nullable', 'array'],
            'customer.address.street' => ['nullable', 'string', 'max:255'],
            'customer.address.building_number' => ['nullable', 'string', 'max:16'],
            'customer.address.additional_number' => ['nullable', 'string', 'max:16'],
            'customer.address.district' => ['nullable', 'string', 'max:255'],
            'customer.address.city' => ['nullable', 'string', 'max:255'],
            'customer.address.postal_code' => ['nullable', 'string', 'max:16'],
            'customer.address.country_subentity' => ['nullable', 'string', 'max:127'],
            'customer.address.country_code' => ['nullable', 'string', 'regex:/^[A-Za-z]{2}$/'],

            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.name' => ['required', 'string', 'max:1000'],
            'lines.*.name_ar' => ['nullable', 'string', 'max:1000'],
            'lines.*.quantity' => ['required', new DecimalString(self::MAX_QUANTITY_SCALE, '0', minExclusive: true)],
            'lines.*.unit_price' => ['required', new DecimalString(self::MAX_PRICE_SCALE, '0')],
            // A line allowance is an amount (BT-136): two decimals at most.
            'lines.*.discount' => ['nullable', new DecimalString($amountScale, '0')],
            'lines.*.unit_code' => ['nullable', 'string', 'max:16'],
            'lines.*.vat_category' => ['required', 'string', 'max:8'],
            'lines.*.vat_rate' => ['required', new DecimalString(2, '0', '100')],
            'lines.*.exemption_reason_code' => ['nullable', 'string', 'max:32', 'regex:/^[A-Z0-9-]+$/'],
            'lines.*.exemption_reason_text' => ['nullable', 'string', 'max:1000'],
            'lines.*.product_id' => ['nullable', 'uuid'],

            'allowance_charges' => ['nullable', 'array', 'max:100'],
            'allowance_charges.*.type' => ['required', Rule::in(['allowance', 'charge'])],
            'allowance_charges.*.amount' => ['required', new DecimalString($amountScale, '0', minExclusive: true)],
            'allowance_charges.*.vat_category' => ['required', 'string', 'max:8'],
            'allowance_charges.*.vat_rate' => ['required', new DecimalString(2, '0', '100')],
            'allowance_charges.*.reason' => ['nullable', 'string', 'max:255'],
            'allowance_charges.*.reason_code' => ['nullable', 'string', 'max:16'],

            'prepaid_amount' => ['nullable', new DecimalString($amountScale, '0')],
            'payment' => ['nullable', 'array'],
            'payment.means_code' => ['nullable', 'string', 'max:16'],
            'payment.note' => ['nullable', 'string', 'max:1000'],
            'external_ref' => ['nullable', 'string', 'max:255'],
            'auto_submit' => ['sometimes', 'boolean'],
            'metadata' => ['nullable', 'array', 'max:50'],
            'metadata.*' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function toData(): CreateDocumentData
    {
        $principal = $this->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);
        $customer = $this->input('customer');

        return new CreateDocumentData(
            type: DocumentType::Invoice,
            kind: InvoiceKind::from($this->input('kind')),
            number: new DocumentNumber($this->input('number')),
            issueDate: $this->input('issue_date'),
            issueTime: $this->input('issue_time'),
            currency: new CurrencyCode($this->input('currency')),
            lines: array_map(fn (array $line) => new LineInput(
                name: $line['name'],
                quantity: Decimal::parse($line['quantity'], self::MAX_QUANTITY_SCALE),
                unitPrice: Decimal::parse($line['unit_price'], self::MAX_PRICE_SCALE),
                vatCategory: strtoupper($line['vat_category']),
                vatRate: Decimal::parse($line['vat_rate'], 2),
                discount: isset($line['discount']) ? Decimal::parse($line['discount'], (int) config('fatoora.calculation.scale')) : null,
                nameAr: $line['name_ar'] ?? null,
                unitCode: $line['unit_code'] ?? null,
                exemptionReasonCode: $line['exemption_reason_code'] ?? null,
                exemptionReasonText: $line['exemption_reason_text'] ?? null,
                productId: $line['product_id'] ?? null,
            ), array_values($this->input('lines'))),
            source: 'api',
            environment: $principal instanceof ApiKeyPrincipal ? $principal->environment : 'test',
            allowanceCharges: array_map(fn (array $item) => new AllowanceChargeInput(
                isCharge: $item['type'] === 'charge',
                amount: Decimal::parse($item['amount'], (int) config('fatoora.calculation.scale')),
                vatCategory: strtoupper($item['vat_category']),
                vatRate: Decimal::parse($item['vat_rate'], 2),
                reason: $item['reason'] ?? null,
                reasonCode: $item['reason_code'] ?? null,
            ), array_values($this->input('allowance_charges', []))),
            supplyDate: $this->input('supply_date'),
            exchangeRate: $this->filled('exchange_rate') ? Decimal::parse($this->input('exchange_rate'), 10) : null,
            customerId: $this->input('customer_id'),
            buyer: is_array($customer) ? [
                'name' => $customer['name'],
                'name_ar' => $customer['name_ar'] ?? null,
                'vat_number' => isset($customer['vat_number']) ? (new VatNumber($customer['vat_number']))->value : null,
                'commercial_registration' => null,
                'other_id' => $customer['other_id'] ?? null,
                'other_id_scheme' => $customer['other_id_scheme'] ?? null,
                'address' => isset($customer['address']) ? [
                    ...array_fill_keys(['street', 'building_number', 'additional_number', 'district', 'city', 'postal_code', 'country_subentity'], null),
                    ...$customer['address'],
                    'country_code' => isset($customer['address']['country_code']) ? strtoupper($customer['address']['country_code']) : null,
                ] : null,
            ] : null,
            prepaid: $this->filled('prepaid_amount') ? Decimal::parse($this->input('prepaid_amount'), (int) config('fatoora.calculation.scale')) : null,
            payment: $this->input('payment'),
            externalRef: $this->input('external_ref'),
            autoSubmit: $this->boolean('auto_submit', true),
            metadata: $this->input('metadata'),
        );
    }

    private function vatNumberRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && ! VatNumber::matches(preg_replace('/\s+/', '', $value) ?? '')) {
                $fail('The VAT number format is not valid.');
            }
        };
    }
}
