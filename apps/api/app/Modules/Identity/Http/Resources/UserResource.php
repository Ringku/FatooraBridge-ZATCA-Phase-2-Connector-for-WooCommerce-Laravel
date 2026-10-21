<?php

namespace App\Modules\Identity\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $rolesByOrganization = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $this->resource->getMorphClass())
            ->where('model_has_roles.model_id', $this->id)
            ->get(['model_has_roles.organization_id', 'roles.name'])
            ->groupBy('organization_id')
            ->map(fn ($rows) => $rows->pluck('name')->values()->all());

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'locale' => $this->locale,
            'mfa_enabled' => $this->mfa_enabled,
            'organizations' => $this->organizations()
                ->wherePivot('status', 'active')
                ->orderBy('legal_name')
                ->get()
                ->map(fn ($organization) => [
                    'id' => $organization->id,
                    'type' => $organization->type->value,
                    'legal_name' => $organization->legal_name,
                    'roles' => $rolesByOrganization->get($organization->id, []),
                ])
                ->all(),
        ];
    }
}
