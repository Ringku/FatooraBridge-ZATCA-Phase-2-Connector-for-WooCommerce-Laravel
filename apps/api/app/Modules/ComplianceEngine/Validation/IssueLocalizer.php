<?php

namespace App\Modules\ComplianceEngine\Validation;

/**
 * Shows our own validation issues in the request language (lang/{locale}/issues.php).
 *
 * Issues are stored in English. Only codes we wrote are translated; messages that came from the
 * official ZATCA SDK, the UBL schema or ZATCA's API have no entry and stay verbatim. The code,
 * field and reference never change, so integrations can keep matching on them.
 */
final class IssueLocalizer
{
    /**
     * @param  array<string, mixed>  $issue  At least code, field, message, solution.
     * @return array<string, mixed>
     */
    public function localize(array $issue, ?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $key = "issues.codes.{$issue['code']}";
        if ($locale === 'en' || ! trans()->hasForLocale($key, $locale)) {
            return $issue;
        }

        [$message, $solution] = trans($key, [], $locale);
        $replace = $this->placeholders($issue, $locale);

        return [
            ...$issue,
            'message' => strtr($message, $replace),
            'solution' => $solution === null ? $issue['solution'] : strtr($solution, $replace),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @return list<array<string, mixed>>
     */
    public function localizeAll(array $issues, ?string $locale = null): array
    {
        return array_map(fn (array $issue) => $this->localize($issue, $locale), $issues);
    }

    /** Applies to a ValidationReport::toArray() result: errors, warnings and each layer's issues. */
    public function localizeReport(array $report, ?string $locale = null): array
    {
        foreach (['errors', 'warnings'] as $group) {
            if (isset($report[$group])) {
                $report[$group] = $this->localizeAll($report[$group], $locale);
            }
        }
        foreach ($report['layers'] ?? [] as $i => $layer) {
            $report['layers'][$i]['issues'] = $this->localizeAll($layer['issues'] ?? [], $locale);
        }

        return $report;
    }

    /** @return array<string, string> */
    private function placeholders(array $issue, string $locale): array
    {
        $field = (string) ($issue['field'] ?? '');
        $replace = [];

        $part = substr($field, (int) strrpos($field, '.') + (str_contains($field, '.') ? 1 : 0));
        if (trans()->hasForLocale("issues.address_parts.{$part}", $locale)) {
            $replace[':part'] = trans("issues.address_parts.{$part}", [], $locale);
        }

        if (preg_match('/^qr\.tag(\d)$/', $field, $m) === 1) {
            $replace[':tag'] = $m[1];
            $replace[':label'] = (string) trans("issues.qr_tags.{$m[1]}", [], $locale);
        }

        // "Use one of: 10, 30, 42." -> the accepted codes, which are the same in every language.
        if (preg_match('/one of: (.+?)(?: \(|\.$)/', (string) ($issue['solution'] ?? ''), $m) === 1) {
            $replace[':list'] = $m[1];
        }

        return $replace;
    }
}
