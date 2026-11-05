<?php

namespace App\Modules\Documents\Http\Resources;

use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Models\DocumentAllowanceCharge;
use App\Modules\Documents\Domain\Models\DocumentLine;
use App\Modules\Documents\Domain\Models\DocumentReference;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'uuid' => $this->zatca_uuid,
            'type' => $this->document_type->value,
            'kind' => $this->invoice_kind->value,
            'number' => $this->number,
            'status' => $this->status->value,
            // Kept separate on purpose: local checks, the official SDK and ZATCA's answer are
            // three different things and must never be presented as one verdict.
            'statuses' => [
                'local_validation' => $this->local_validation_status,
                'sdk_validation' => $this->sdk_validation_status,
                'zatca' => $this->zatca_status,
            ],
            'environment' => $this->environment,
            'issue_date' => $this->issue_date->format('Y-m-d'),
            'issue_time' => $this->issue_time,
            'supply_date' => $this->supply_date?->format('Y-m-d'),
            'currency' => $this->currency,
            'exchange_rate' => $this->exchange_rate,
            'seller' => $this->seller_snapshot,
            'buyer' => $this->buyer_snapshot,
            'totals' => [
                'line_extension' => $this->total_line_extension,
                'allowances' => $this->total_allowances,
                'charges' => $this->total_charges,
                'tax_exclusive' => $this->total_excl_vat,
                'tax' => $this->total_vat,
                'tax_inclusive' => $this->total_incl_vat,
                'prepaid' => $this->prepaid_amount,
                'payable' => $this->payable_amount,
            ],
            'tax_breakdown' => $this->tax_breakdown,
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn (DocumentLine $line) => [
                'line_no' => $line->line_no,
                'name' => $line->name,
                'name_ar' => $line->name_ar,
                'quantity' => $line->quantity,
                'unit_code' => $line->unit_code,
                'unit_price' => $line->unit_price,
                'discount' => $line->line_discount,
                'net_amount' => $line->line_extension,
                'vat_category' => $line->vat_category,
                'vat_rate' => $line->vat_rate,
                'vat_amount' => $line->vat_amount,
                'total_incl_vat' => $line->line_total_incl_vat,
                'exemption_reason_code' => $line->exemption_reason_code,
                'exemption_reason_text' => $line->exemption_reason_text,
            ])->all()),
            'allowance_charges' => $this->whenLoaded('allowanceCharges', fn () => $this->allowanceCharges->map(fn (DocumentAllowanceCharge $item) => [
                'type' => $item->is_charge ? 'charge' : 'allowance',
                'amount' => $item->amount,
                'vat_category' => $item->vat_category,
                'vat_rate' => $item->vat_rate,
                'vat_amount' => $item->vat_amount,
                'reason' => $item->reason,
                'reason_code' => $item->reason_code,
            ])->all()),
            'billing_references' => $this->whenLoaded('references', fn () => $this->references->map(fn (DocumentReference $reference) => [
                'invoice_id' => $reference->referenced_document_id,
                'number' => $reference->referenced_number,
                'issue_date' => $reference->referenced_issue_date?->format('Y-m-d'),
                'reason' => $reference->reason,
                'reason_code' => $reference->reason_code,
            ])->all()),
            'external_ref' => $this->external_ref,
            'source' => $this->source,
            'auto_submit' => $this->auto_submit,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
