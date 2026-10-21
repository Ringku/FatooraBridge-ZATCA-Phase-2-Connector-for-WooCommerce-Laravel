<?php

namespace App\Modules\ComplianceEngine\Validation\Sdk;

use App\Modules\ComplianceEngine\Contracts\Validation\LayerResult;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;

/**
 * Parses the log output of the ZATCA SDK CLI ("fatoora -validate").
 *
 * Observed format (SDK 3.0.8): "[XSD|EN|KSA|...] validation result : PASSED|FAILED", then
 * "<level> ... - CODE : <code>, MESSAGE : <text>" lines under "... validation errors :" or
 * "... validation warnings :", and "*** GLOBAL VALIDATION RESULT = PASSED|FAILED".
 */
final class SdkOutputParser
{
    /**
     * @param  list<string>  $deferredUntilSigned  rule codes that only an unsigned document can fail
     */
    public function parse(string $output, string $version, bool $signed, array $deferredUntilSigned, int $durationMs): LayerResult
    {
        if (preg_match('/GLOBAL VALIDATION RESULT = (PASSED|FAILED)/', $output, $global) !== 1) {
            return new LayerResult(ValidationLayer::ZatcaSdk, LayerStatus::Unavailable, validatorVersion: $version, durationMs: $durationMs, note: 'The SDK produced no validation result: '.mb_substr(trim($output), -500));
        }

        $issues = [];
        $severity = ValidationIssue::ERROR;
        $deferred = [];
        foreach (preg_split('/\R/', $output) as $line) {
            if (preg_match('/validation (errors|warnings) :/i', $line, $section) === 1) {
                $severity = strtolower($section[1]) === 'warnings' ? ValidationIssue::WARNING : ValidationIssue::ERROR;

                continue;
            }
            if (preg_match('/CODE : ([^,]+), MESSAGE : (.*)$/', $line, $match) !== 1) {
                continue;
            }

            $code = trim($match[1]);
            if (! $signed && in_array($code, $deferredUntilSigned, true)) {
                $deferred[] = $code;

                continue;
            }

            $issues[] = new ValidationIssue(
                code: $code,
                message: trim(preg_replace('/^\[[^\]]+\]-/', '', trim($match[2])) ?? $match[2]),
                layer: ValidationLayer::ZatcaSdk,
                severity: $code === 'SaxonApiException' ? ValidationIssue::ERROR : $severity,
                solution: $code === 'SaxonApiException' ? 'The official SDK failed internally while evaluating this document (see register Z-SDK-01).' : null,
                source: 'zatca_sdk',
                reference: "ZATCA SDK {$version}",
            );
        }

        $result = LayerResult::fromIssues(ValidationLayer::ZatcaSdk, $issues, $version, $durationMs);
        $note = $deferred === [] ? null : 'Checked again after signing: '.implode(', ', array_unique($deferred)).'.';

        return new LayerResult($result->layer, $result->status, $result->issues, $version, $durationMs, $note);
    }
}
