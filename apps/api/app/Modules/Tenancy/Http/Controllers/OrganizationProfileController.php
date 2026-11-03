<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Contracts\AuditLogger;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Business profile of the current organization: the seller data every document carries.
 * Formats mirror the seller business rules (XML Std v1.2 BR-KSA-08/09/37/40/66), so the
 * onboarding wizard can stop the user before an OTP is spent on an incomplete profile.
 */
class OrganizationProfileController extends Controller
{
    /** Fields the seller rules require before documents can be issued. */
    private const REQUIRED = ['legal_name', 'vat_number', 'commercial_registration', 'street', 'building_number', 'district', 'city', 'postal_code', 'country_code'];

    private const FIELDS = ['legal_name', 'legal_name_ar', 'vat_number', 'commercial_registration', 'street', 'building_number', 'additional_number', 'district', 'city', 'postal_code', 'country_code', 'country_subentity'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    /** GET /app/organization */
    public function show(): JsonResponse
    {
        Gate::authorize('organization.view');

        return ApiResponse::ok($this->present($this->organization()));
    }

    /** PUT /app/organization */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('organization.manage');
        $input = $request->validate([
            'legal_name' => ['required', 'string', 'max:255'],
            'legal_name_ar' => ['nullable', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', 'regex:/^3\d{13}3$/'],
            'commercial_registration' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+$/'],
            'street' => ['nullable', 'string', 'max:255'],
            'building_number' => ['nullable', 'string', 'regex:/^\d{4}$/'],
            'additional_number' => ['nullable', 'string', 'max:16', 'regex:/^\d+$/'],
            'district' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'regex:/^\d{5}$/'],
            'country_code' => ['nullable', 'string', 'size:2', 'alpha'],
            'country_subentity' => ['nullable', 'string', 'max:127'],
        ], [
            'vat_number.regex' => 'The VAT number must have 15 digits and start and end with 3.',
            'building_number.regex' => 'The building number must be exactly 4 digits.',
            'postal_code.regex' => 'The postal code must be exactly 5 digits.',
            'commercial_registration.regex' => 'The commercial registration may contain letters and digits only.',
        ]);

        $organization = $this->organization();
        $before = $organization->only(self::FIELDS);
        $values = array_merge(array_fill_keys(self::FIELDS, null), $input);
        $values['country_code'] = isset($values['country_code']) ? strtoupper($values['country_code']) : null;
        $organization->fill($values)->save();

        $this->audit->record('organization.profile_updated', 'organization', $organization->id, before: $before, after: $organization->only(self::FIELDS));

        return ApiResponse::ok($this->present($organization));
    }

    private function organization(): Organization
    {
        return Organization::query()->findOrFail($this->tenant->require());
    }

    /** @return array<string, mixed> */
    private function present(Organization $organization): array
    {
        $missing = array_values(array_filter(self::REQUIRED, fn (string $field) => blank($organization->{$field})));

        return [
            'id' => $organization->id,
            'type' => $organization->type->value,
            ...$organization->only(self::FIELDS),
            'missing_fields' => $missing,
            'complete' => $missing === [],
        ];
    }
}
