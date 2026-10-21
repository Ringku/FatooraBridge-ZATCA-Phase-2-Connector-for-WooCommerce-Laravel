<?php

namespace App\Modules\Documents\Domain\Models;

use App\Modules\Tenancy\Domain\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DocumentLine extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $guarded = [];
}
