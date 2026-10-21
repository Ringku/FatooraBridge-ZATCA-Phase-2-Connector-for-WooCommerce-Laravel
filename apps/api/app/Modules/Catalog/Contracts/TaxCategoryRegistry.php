<?php

namespace App\Modules\Catalog\Contracts;

use Illuminate\Support\Facades\DB;

/**
 * VAT categories and exemption reason codes known to the platform, with their rules.
 */
final class TaxCategoryRegistry
{
    /** @var array<string, object{code: string, rate_rule: string, requires_exemption_reason: bool}>|null */
    private ?array $categories = null;

    /** @var array<string, object{code: string, tax_category_code: string, text_en: string, free_text: bool}>|null */
    private ?array $reasons = null;

    public function exists(string $code): bool
    {
        return isset($this->categories()[$code]);
    }

    /** True when the category only allows a positive rate (otherwise the rate must be zero). */
    public function requiresPositiveRate(string $code): bool
    {
        return $this->categories()[$code]->rate_rule === 'positive';
    }

    public function requiresExemptionReason(string $code): bool
    {
        return (bool) $this->categories()[$code]->requires_exemption_reason;
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->categories());
    }

    /** @return list<string> */
    public function exemptionCodesFor(string $category): array
    {
        return array_values(array_map(
            fn (object $reason) => $reason->code,
            array_filter($this->reasons(), fn (object $reason) => $reason->tax_category_code === $category),
        ));
    }

    public function isExemptionCodeFor(string $code, string $category): bool
    {
        return ($this->reasons()[$code]->tax_category_code ?? null) === $category;
    }

    /** True when the taxpayer writes the reason text (e.g. VATEX-SA-OOS) instead of the fixed text. */
    public function exemptionRequiresFreeText(string $code): bool
    {
        return (bool) $this->reasons()[$code]->free_text;
    }

    /** The official reason text that must accompany a fixed-text code. */
    public function exemptionText(string $code): string
    {
        return $this->reasons()[$code]->text_en;
    }

    /** @return array<string, object> */
    private function categories(): array
    {
        return $this->categories ??= DB::table('tax_categories')
            ->get(['code', 'rate_rule', 'requires_exemption_reason'])
            ->keyBy('code')
            ->all();
    }

    /** @return array<string, object> */
    private function reasons(): array
    {
        return $this->reasons ??= DB::table('tax_exemption_reasons')
            ->get(['code', 'tax_category_code', 'text_en', 'free_text'])
            ->keyBy('code')
            ->all();
    }
}
