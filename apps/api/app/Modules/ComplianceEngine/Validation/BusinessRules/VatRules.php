<?php

namespace App\Modules\ComplianceEngine\Validation\BusinessRules;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalDocument;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;
use Brick\Math\RoundingMode;

/**
 * VAT combinations, including where the official SDK 3.0.8 is stricter than the
 * XML Implementation Standard text (reported as warnings; see register Z-SDK-*).
 */
final class VatRules implements BusinessRule
{
    use RuleIssues;

    public function check(CanonicalDocument $document): array
    {
        $categories = array_unique(array_map(fn (TaxSubtotal $subtotal) => $subtotal->category, $document->taxSubtotals));
        $issues = [];

        // EN 16931 BR-O-11/12 as applied by the ZATCA SDK.
        if (in_array('O', $categories, true) && count($categories) > 1) {
            $issues[] = $this->error('NOT_SUBJECT_TO_VAT_MIXED', 'lines', 'Items "not subject to VAT" (category O) cannot be combined with other VAT categories in one document.', 'Issue a separate document for the category O items.', 'EN 16931 BR-O-11, BR-O-12 (ZATCA SDK)');
        }

        if (in_array('S', $categories, true) && array_intersect($categories, ['Z', 'E']) !== []) {
            $issues[] = $this->warning('SDK_STANDARD_WITH_EXEMPTIONS', 'lines', 'The official ZATCA SDK 3.0.8 rejects documents that combine standard-rated items with zero-rated or exempt items (its BR-S-10 check), although the XML standard\'s own example (§9.6) combines them.', 'Issue standard-rated and zero-rated/exempt items on separate documents until ZATCA confirms.', 'Register Z-SDK-03');
        }

        if ($document->kind === InvoiceKind::Simplified) {
            foreach ($document->lines as $i => $line) {
                $exact = $line->netAmount->multipliedBy($line->vatRate)->dividedBy(100, 10);
                if (! $exact->isEqualTo($exact->toScale(2, RoundingMode::Down))) {
                    $issues[] = $this->warning('SDK_LINE_VAT_NOT_EXACT', "lines.{$i}", 'This line\'s VAT has more than two decimals before rounding; the official ZATCA SDK 3.0.8 (BR-KSA-50) reports such lines on simplified documents even though rounding to two decimals is required.', 'If the SDK result matters, choose a price where quantity x price x rate gives at most two decimals.', 'Register Z-SDK-02');
                }
            }
        }

        return $issues;
    }
}
