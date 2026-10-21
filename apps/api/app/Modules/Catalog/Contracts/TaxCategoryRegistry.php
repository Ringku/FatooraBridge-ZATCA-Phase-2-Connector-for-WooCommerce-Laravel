<?php

namespace App\Modules\Catalog\Contracts;

use Illuminate\Support\Facades\DB;

/**
 * VAT categories known to the platform (table tax_categories) and their rules.
 */
final class TaxCategoryRegistry
{
    /** @var array<string, object{code: string, rate_rule: string, requires_exemption_reason: bool}>|null */
    private ?array $categories = null;

    public function exists(string $code): bool
    {
        return isset($this->all()[$code]);
    }

    /** True when the category only allows a positive rate (otherwise the rate must be zero). */
    public function requiresPositiveRate(string $code): bool
    {
        return $this->all()[$code]->rate_rule === 'positive';
    }

    public function requiresExemptionReason(string $code): bool
    {
        return (bool) $this->all()[$code]->requires_exemption_reason;
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->all());
    }

    /** @return array<string, object> */
    private function all(): array
    {
        return $this->categories ??= DB::table('tax_categories')
            ->get(['code', 'rate_rule', 'requires_exemption_reason'])
            ->keyBy('code')
            ->all();
    }
}
