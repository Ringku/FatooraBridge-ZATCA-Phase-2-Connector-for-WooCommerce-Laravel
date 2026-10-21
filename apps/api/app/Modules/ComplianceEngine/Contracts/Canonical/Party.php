<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

/**
 * Seller or buyer as captured at issue time.
 */
final readonly class Party
{
    public function __construct(
        public string $name,
        public ?string $nameAr = null,
        public ?string $vatNumber = null,
        public ?string $commercialRegistration = null,
        public ?string $otherId = null,
        public ?string $otherIdScheme = null,
        public ?Address $address = null,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'],
            nameAr: $data['name_ar'] ?? null,
            vatNumber: $data['vat_number'] ?? null,
            commercialRegistration: $data['commercial_registration'] ?? null,
            otherId: $data['other_id'] ?? null,
            otherIdScheme: $data['other_id_scheme'] ?? null,
            address: isset($data['address']) ? Address::fromArray($data['address']) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'name_ar' => $this->nameAr,
            'vat_number' => $this->vatNumber,
            'commercial_registration' => $this->commercialRegistration,
            'other_id' => $this->otherId,
            'other_id_scheme' => $this->otherIdScheme,
            'address' => $this->address?->toArray(),
        ];
    }
}
