<?php

namespace App\Modules\ZatcaGateway\Contracts;

use Illuminate\Support\Facades\DB;

/**
 * Merchant-facing explanations of ZATCA codes (docs/architecture/05 §8). ZATCA's own code and
 * message are always kept verbatim next to it; an entry that is not verified against an
 * official source is labelled as FatooraBridge's interpretation.
 */
final class ErrorCatalog
{
    public const INTERPRETATION_LABEL = 'FatooraBridge interpretation';

    /** @var array<string, object|null> */
    private array $cache = [];

    /**
     * @return array{verified: bool, label: ?string, title: string, cause: ?string, fix: ?string, reference: ?string}|null
     */
    public function explain(string $source, ?string $code, ?string $locale = null): ?array
    {
        $locale ??= app()->getLocale();
        if ($code === null || $code === '') {
            return null;
        }

        $key = "{$source}|{$code}";
        $entry = array_key_exists($key, $this->cache)
            ? $this->cache[$key]
            : $this->cache[$key] = DB::table('zatca_error_catalog')->where('source', $source)->where('code', $code)->first();
        if ($entry === null) {
            return null;
        }

        $text = fn (string $field) => $locale === 'ar' && filled($entry->{"{$field}_ar"} ?? null) ? $entry->{"{$field}_ar"} : $entry->{"{$field}_en"};

        return [
            'verified' => (bool) $entry->verified,
            'label' => $entry->verified ? null : self::INTERPRETATION_LABEL,
            'title' => $text('title'),
            'cause' => $text('cause'),
            'fix' => $text('fix'),
            'reference' => $entry->doc_reference,
        ];
    }
}
