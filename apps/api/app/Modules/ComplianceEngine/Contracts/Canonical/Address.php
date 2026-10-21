<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

final readonly class Address
{
    public function __construct(
        public ?string $street = null,
        public ?string $buildingNumber = null,
        public ?string $additionalNumber = null,
        public ?string $district = null,
        public ?string $city = null,
        public ?string $postalCode = null,
        public ?string $countryCode = null,
        /** Region / province (cbc:CountrySubentity). */
        public ?string $countrySubentity = null,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            street: $data['street'] ?? null,
            buildingNumber: $data['building_number'] ?? null,
            additionalNumber: $data['additional_number'] ?? null,
            district: $data['district'] ?? null,
            city: $data['city'] ?? null,
            postalCode: $data['postal_code'] ?? null,
            countryCode: $data['country_code'] ?? null,
            countrySubentity: $data['country_subentity'] ?? null,
        );
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'street' => $this->street,
            'building_number' => $this->buildingNumber,
            'additional_number' => $this->additionalNumber,
            'district' => $this->district,
            'city' => $this->city,
            'postal_code' => $this->postalCode,
            'country_code' => $this->countryCode,
            'country_subentity' => $this->countrySubentity,
        ];
    }
}
