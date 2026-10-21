<?php

namespace App\Modules\Documents\Domain\Models;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Tenancy\Domain\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Invoice, credit note or debit note (Decision D4: one table, one ICV chain per EGS unit).
 */
class Document extends Model
{
    use BelongsToOrganization, HasUuids;

    /** Status changes go through DocumentStateMachine only. */
    protected $guarded = ['status'];

    protected function casts(): array
    {
        return [
            'document_type' => DocumentType::class,
            'invoice_kind' => InvoiceKind::class,
            'status' => DocumentStatus::class,
            'issue_date' => 'date:Y-m-d',
            'supply_date' => 'date:Y-m-d',
            'seller_snapshot' => 'array',
            'buyer_snapshot' => 'array',
            'payment' => 'array',
            'tax_breakdown' => 'array',
            'metadata' => 'array',
            'auto_submit' => 'boolean',
            'issued_at' => 'datetime',
        ];
    }

    /** @return HasMany<DocumentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class)->orderBy('line_no');
    }

    /** @return HasMany<DocumentAllowanceCharge, $this> */
    public function allowanceCharges(): HasMany
    {
        return $this->hasMany(DocumentAllowanceCharge::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<DocumentReference, $this> */
    public function references(): HasMany
    {
        return $this->hasMany(DocumentReference::class);
    }

    /** @return HasMany<DocumentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(DocumentEvent::class)->orderBy('occurred_at')->orderBy('id');
    }
}
