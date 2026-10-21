<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::defaults()],
            'organization_name' => ['required', 'string', 'max:255'],
            // Platform organizations are never self-service.
            'organization_type' => ['sometimes', Rule::in([OrganizationType::Merchant->value, OrganizationType::Agency->value])],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
        ];
    }
}
