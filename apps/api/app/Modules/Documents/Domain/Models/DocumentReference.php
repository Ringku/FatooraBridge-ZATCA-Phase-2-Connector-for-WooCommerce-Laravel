<?php

namespace App\Modules\Documents\Domain\Models;

use App\Modules\Tenancy\Domain\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DocumentReference extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['referenced_issue_date' => 'date:Y-m-d'];
    }
}
