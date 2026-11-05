<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Data;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Builder for the body of POST /api/v1/invoices. Amounts are decimal strings, never floats.
 * The API computes VAT and totals itself and validates the result; the builder only keeps
 * the shape right.
 *
 *     InvoiceData::simplified('INV-1001')
 *         ->customer('Walk-in customer')
 *         ->line('Arabic coffee 500 g', quantity: '2', unitPrice: '50.00', vat: VatCategory::standard())
 *         ->paidBy(PaymentMeans::CARD);
 */
class InvoiceData
{
    /** @var array<string, mixed> */
    protected array $data;

    final protected function __construct(string $kind, string $number)
    {
        $this->data = ['number' => $number, 'kind' => $kind, 'currency' => 'SAR', 'lines' => []];
        $this->issuedAt(new DateTimeImmutable('now'));
    }

    /** Simplified tax invoice (B2C), reported to ZATCA after issue. */
    public static function simplified(string $number): static
    {
        return new static('simplified', $number);
    }

    /** Standard tax invoice (B2B), cleared by ZATCA; needs buyer details and the supply date. */
    public static function standard(string $number): static
    {
        return new static('standard', $number);
    }

    /** Issue date and time, stored in Saudi time (Asia/Riyadh). Defaults to now. */
    public function issuedAt(DateTimeInterface $at): static
    {
        $local = DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('Asia/Riyadh'));
        $this->data['issue_date'] = $local->format('Y-m-d');
        $this->data['issue_time'] = $local->format('H:i:s');

        return $this;
    }

    /** Date the goods or services were supplied (required on standard invoices). */
    public function suppliedOn(DateTimeInterface|string $date): static
    {
        $this->data['supply_date'] = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;

        return $this;
    }

    /** Currency other than SAR needs the exchange rate to SAR. */
    public function currency(string $code, ?string $exchangeRate = null): static
    {
        $this->data['currency'] = strtoupper($code);
        if ($exchangeRate !== null) {
            $this->data['exchange_rate'] = $exchangeRate;
        }

        return $this;
    }

    /**
     * Inline buyer. Standard invoices need the VAT number (or another id) and the national address.
     *
     * @param  array{street?: string, building_number?: string, additional_number?: string, district?: string, city?: string, postal_code?: string, country_subentity?: string, country_code?: string}|null  $address
     */
    public function customer(
        string $name,
        ?string $vatNumber = null,
        ?array $address = null,
        ?string $nameAr = null,
        ?string $otherId = null,
        ?string $otherIdScheme = null,
    ): static {
        unset($this->data['customer_id']);
        $this->data['customer'] = array_filter([
            'name' => $name,
            'name_ar' => $nameAr,
            'vat_number' => $vatNumber,
            'other_id' => $otherId,
            'other_id_scheme' => $otherIdScheme,
            'address' => $address,
        ], fn ($value) => $value !== null);

        return $this;
    }

    /** Buyer stored in FatooraBridge. */
    public function customerId(string $id): static
    {
        unset($this->data['customer']);
        $this->data['customer_id'] = $id;

        return $this;
    }

    /** Adds a line. $discount is an amount, not a percentage. */
    public function line(
        string $name,
        string $quantity,
        string $unitPrice,
        VatCategory $vat,
        ?string $discount = null,
        ?string $nameAr = null,
        ?string $unitCode = null,
    ): static {
        self::decimal($quantity, 'quantity');
        self::decimal($unitPrice, 'unitPrice');
        if ($discount !== null) {
            self::decimal($discount, 'discount');
        }
        $this->data['lines'][] = array_filter([
            'name' => $name,
            'name_ar' => $nameAr,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'unit_code' => $unitCode,
            ...$vat->toArray(),
        ], fn ($value) => $value !== null);

        return $this;
    }

    /** Document-level discount. */
    public function allowance(string $amount, VatCategory $vat, ?string $reason = null): static
    {
        self::decimal($amount, 'amount');
        $this->data['allowance_charges'][] = array_filter(['type' => 'allowance', 'amount' => $amount, 'reason' => $reason, ...$vat->toArray()], fn ($v) => $v !== null);

        return $this;
    }

    /** Document-level charge; ZATCA needs a reason code (UNTDID 7161) and a reason. */
    public function charge(string $amount, VatCategory $vat, string $reasonCode, string $reason): static
    {
        self::decimal($amount, 'amount');
        $this->data['allowance_charges'][] = ['type' => 'charge', 'amount' => $amount, 'reason_code' => $reasonCode, 'reason' => $reason, ...$vat->toArray()];

        return $this;
    }

    /** Payment means code (see PaymentMeans) and an optional note. */
    public function paidBy(string $meansCode, ?string $note = null): static
    {
        $this->data['payment'] = array_filter(['means_code' => $meansCode, 'note' => $note], fn ($value) => $value !== null);

        return $this;
    }

    /** Your own reference (e.g. order id); the API refuses a second document with it. */
    public function externalRef(string $reference): static
    {
        $this->data['external_ref'] = $reference;

        return $this;
    }

    /** Keep the document signed but do not submit it to ZATCA until submit() is called. */
    public function withoutAutoSubmit(): static
    {
        $this->data['auto_submit'] = false;

        return $this;
    }

    /** @param  array<string, string>  $metadata */
    public function metadata(array $metadata): static
    {
        $this->data['metadata'] = $metadata;

        return $this;
    }

    /** @return array<string, mixed> API request body. */
    public function toArray(): array
    {
        if ($this->data['lines'] === []) {
            throw new InvalidArgumentException('A document needs at least one line.');
        }

        return $this->data;
    }

    private static function decimal(string $value, string $field): void
    {
        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be a non-negative decimal string like \"50.00\", got \"{$value}\".");
        }
    }
}
