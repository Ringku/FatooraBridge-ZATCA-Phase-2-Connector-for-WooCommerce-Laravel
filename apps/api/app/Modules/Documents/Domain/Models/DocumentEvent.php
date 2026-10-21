<?php

namespace App\Modules\Documents\Domain\Models;

use App\Modules\Tenancy\Domain\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only timeline entry (the runtime role cannot update or delete these rows).
 */
class DocumentEvent extends Model
{
    use BelongsToOrganization, HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
