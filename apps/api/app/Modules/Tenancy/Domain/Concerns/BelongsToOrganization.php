<?php

namespace App\Modules\Tenancy\Domain\Concerns;

use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Application-layer tenant isolation; row-level security is the second layer.
 * Queries are limited to the current organization and new rows are stamped with it.
 * Without a context, queries return nothing and creating a row throws.
 *
 * @mixin Model
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $query) {
            $organizationId = app(TenantContext::class)->id();

            $organizationId === null
                ? $query->whereRaw('false')
                : $query->where($query->qualifyColumn('organization_id'), $organizationId);
        });

        static::creating(function (Model $model) {
            $model->setAttribute('organization_id', $model->getAttribute('organization_id') ?? app(TenantContext::class)->require());
        });
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
