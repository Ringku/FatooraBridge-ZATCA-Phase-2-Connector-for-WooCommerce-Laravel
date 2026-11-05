<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * The request was refused as invalid (422): malformed fields (VALIDATION_FAILED) or document
 * rules (INVALID_INVOICE). Not retryable until the data changes.
 */
class ValidationException extends FatooraBridgeException
{
    /**
     * Messages per field, e.g. ['customer.vat_number' => ['The VAT number format is not valid.']].
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        $errors = [];
        foreach ($this->details as $detail) {
            $errors[(string) ($detail['field'] ?? $detail['code'] ?? '')][] = (string) ($detail['message'] ?? '');
        }

        return $errors;
    }

    /** Issue codes, e.g. ['BUYER_REQUIRED', 'CREDIT_EXCEEDS_INVOICE']. */
    public function codes(): array
    {
        return array_values(array_filter(array_map(fn (array $detail) => $detail['code'] ?? null, $this->details)));
    }
}
