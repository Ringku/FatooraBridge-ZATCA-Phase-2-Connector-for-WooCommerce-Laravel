<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Data;

use DateTimeInterface;

/**
 * Builder for credit and debit notes: an invoice body plus the corrected invoice and reason.
 *
 *     NoteData::for($invoice->id, 'CN-1001', reason: 'Returned goods')
 *         ->line('Arabic coffee 500 g', quantity: '1', unitPrice: '50.00', vat: VatCategory::standard())
 *         ->paidBy(PaymentMeans::CARD);
 *
 * With an invoice issued through FatooraBridge, its number, issue date, kind and buyer are
 * taken over by the API. For an invoice issued elsewhere use forExternalInvoice().
 */
final class NoteData extends InvoiceData
{
    /** Note for an invoice issued through FatooraBridge. */
    public static function for(string $originalInvoiceId, string $number, string $reason, ?string $reasonCode = null): self
    {
        $note = static::simplified($number);
        unset($note->data['kind']);
        $note->data['original_invoice_id'] = $originalInvoiceId;
        $note->reason($reason, $reasonCode);

        return $note;
    }

    /** Note for an invoice issued before FatooraBridge; the kind must be given. */
    public static function forExternalInvoice(string $invoiceNumber, DateTimeInterface|string|null $issueDate, string $kind, string $number, string $reason): self
    {
        $note = new self($kind, $number);
        $note->data['original_invoice'] = array_filter([
            'number' => $invoiceNumber,
            'issue_date' => $issueDate instanceof DateTimeInterface ? $issueDate->format('Y-m-d') : $issueDate,
        ], fn ($value) => $value !== null);
        $note->reason($reason);

        return $note;
    }

    public function reason(string $reason, ?string $reasonCode = null): self
    {
        $this->data['reason'] = $reason;
        if ($reasonCode !== null) {
            $this->data['reason_code'] = $reasonCode;
        }

        return $this;
    }
}
