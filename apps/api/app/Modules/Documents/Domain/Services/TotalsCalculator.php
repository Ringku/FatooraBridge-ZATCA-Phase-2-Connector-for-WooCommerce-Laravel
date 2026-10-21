<?php

namespace App\Modules\Documents\Domain\Services;

use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalAllowanceCharge;
use App\Modules\ComplianceEngine\Contracts\Canonical\CanonicalLine;
use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentTotals;
use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;
use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\CalculationFailed;
use App\Modules\Documents\Domain\Calculation\CalculationPolicy;
use App\Modules\Documents\Domain\Calculation\CalculationResult;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\Calculation\VatStrategy;
use Brick\Math\BigDecimal;

/**
 * Computes line amounts, the VAT breakdown and document totals from raw input.
 *
 * Pure and deterministic: the same input and policy always give the same result, which is
 * what lets the stored document, its XML and its QR code agree. Totals are never accepted
 * from the client; they are always derived here.
 */
final class TotalsCalculator
{
    /**
     * @param  list<LineInput>  $lines
     * @param  list<AllowanceChargeInput>  $allowanceCharges
     *
     * @throws CalculationFailed
     */
    public function calculate(array $lines, array $allowanceCharges, CalculationPolicy $policy, ?BigDecimal $prepaid = null): CalculationResult
    {
        $errors = [];
        $hundred = BigDecimal::of(100);
        $round = fn (BigDecimal $value) => $value->toScale($policy->scale, $policy->rounding);
        $vatOf = fn (BigDecimal $base, BigDecimal $rate) => $round($base->multipliedBy($rate)->dividedBy($hundred, $policy->scale + 10, $policy->rounding));

        /** @var array<string, array{category: string, rate: BigDecimal, taxable: BigDecimal, tax: BigDecimal, code: ?string, text: ?string}> $groups */
        $groups = [];
        $addToGroup = function (string $category, BigDecimal $rate, BigDecimal $taxable, BigDecimal $tax, ?string $code, ?string $text, string $field) use (&$groups, &$errors) {
            $key = $category.'|'.$rate->toScale(4);
            $groups[$key] ??= ['category' => $category, 'rate' => $rate, 'taxable' => BigDecimal::zero(), 'tax' => BigDecimal::zero(), 'code' => null, 'text' => null];
            $groups[$key]['taxable'] = $groups[$key]['taxable']->plus($taxable);
            $groups[$key]['tax'] = $groups[$key]['tax']->plus($tax);

            if ($code !== null || $text !== null) {
                $hasReason = $groups[$key]['code'] !== null || $groups[$key]['text'] !== null;
                if ($hasReason && ($groups[$key]['code'] !== $code || $groups[$key]['text'] !== $text)) {
                    $errors[] = ['code' => 'EXEMPTION_REASON_CONFLICT', 'field' => $field, 'message' => "All amounts in VAT category {$category} at this rate must share one exemption reason."];
                }
                $groups[$key]['code'] ??= $code;
                $groups[$key]['text'] ??= $text;
            }
        };

        $canonicalLines = [];
        foreach ($lines as $i => $line) {
            $gross = $line->quantity->multipliedBy($line->unitPrice);
            $discount = $line->discount ?? BigDecimal::zero();
            if ($discount->isGreaterThan($gross)) {
                $errors[] = ['code' => 'LINE_DISCOUNT_EXCEEDS_GROSS', 'field' => "lines.{$i}.discount", 'message' => 'The discount is larger than quantity x unit price.'];
            }

            // XML Implementation Standard v1.2 §9.3: quantity x price and the line allowance
            // are each rounded to two decimals before the line net amount is formed.
            $net = $round($gross)->minus($round($discount));
            $vat = $vatOf($net, $line->vatRate);
            $addToGroup($line->vatCategory, $line->vatRate, $net, $vat, $line->exemptionReasonCode, $line->exemptionReasonText, "lines.{$i}");

            $canonicalLines[] = new CanonicalLine(
                lineNo: $i + 1,
                name: $line->name,
                quantity: $line->quantity,
                unitPrice: $line->unitPrice,
                discount: $discount,
                netAmount: $net,
                vatCategory: $line->vatCategory,
                vatRate: $line->vatRate,
                vatAmount: $vat,
                totalInclVat: $net->plus($vat),
                nameAr: $line->nameAr,
                unitCode: $line->unitCode,
                exemptionReasonCode: $line->exemptionReasonCode,
                exemptionReasonText: $line->exemptionReasonText,
                productId: $line->productId,
            );
        }

        $canonicalAllowanceCharges = [];
        $allowanceTotal = BigDecimal::zero();
        $chargeTotal = BigDecimal::zero();
        foreach ($allowanceCharges as $i => $item) {
            $amount = $round($item->amount);
            $vat = $vatOf($amount, $item->vatRate);
            $sign = $item->isCharge ? 1 : -1;
            $addToGroup($item->vatCategory, $item->vatRate, $amount->multipliedBy($sign), $vat->multipliedBy($sign), null, null, "allowance_charges.{$i}");

            if ($item->isCharge) {
                $chargeTotal = $chargeTotal->plus($amount);
            } else {
                $allowanceTotal = $allowanceTotal->plus($amount);
            }

            $canonicalAllowanceCharges[] = new CanonicalAllowanceCharge(
                isCharge: $item->isCharge,
                amount: $amount,
                vatCategory: $item->vatCategory,
                vatRate: $item->vatRate,
                vatAmount: $vat,
                reason: $item->reason,
                reasonCode: $item->reasonCode,
            );
        }

        ksort($groups);
        $taxSubtotals = [];
        $taxTotal = BigDecimal::zero();
        foreach ($groups as $group) {
            if ($group['taxable']->isNegative()) {
                $errors[] = ['code' => 'CATEGORY_TAXABLE_NEGATIVE', 'field' => 'allowance_charges', 'message' => "Allowances exceed the taxable amount in VAT category {$group['category']}."];
            }

            $tax = $policy->vatStrategy === VatStrategy::PerCategory
                ? $vatOf($group['taxable'], $group['rate'])
                : $round($group['tax']);
            $taxTotal = $taxTotal->plus($tax);

            $taxSubtotals[] = new TaxSubtotal(
                category: $group['category'],
                rate: $group['rate'],
                taxableAmount: $round($group['taxable']),
                taxAmount: $tax,
                exemptionReasonCode: $group['code'],
                exemptionReasonText: $group['text'],
            );
        }

        $lineExtension = $round(BigDecimal::sum(BigDecimal::zero(), ...array_map(fn (CanonicalLine $l) => $l->netAmount, $canonicalLines)));
        $taxExclusive = $lineExtension->minus($allowanceTotal)->plus($chargeTotal);
        $taxInclusive = $taxExclusive->plus($taxTotal);
        $prepaid = $round($prepaid ?? BigDecimal::zero());
        $payable = $taxInclusive->minus($prepaid);

        if ($payable->isNegative()) {
            $errors[] = ['code' => 'PREPAID_EXCEEDS_TOTAL', 'field' => 'prepaid_amount', 'message' => 'The prepaid amount is larger than the document total.'];
        }

        if ($errors !== []) {
            throw new CalculationFailed($errors);
        }

        return new CalculationResult(
            lines: $canonicalLines,
            allowanceCharges: $canonicalAllowanceCharges,
            taxSubtotals: $taxSubtotals,
            totals: new DocumentTotals(
                lineExtension: $lineExtension,
                allowances: $round($allowanceTotal),
                charges: $round($chargeTotal),
                taxExclusive: $round($taxExclusive),
                tax: $round($taxTotal),
                taxInclusive: $round($taxInclusive),
                prepaid: $prepaid,
                payable: $round($payable),
            ),
            policy: $policy,
        );
    }
}
