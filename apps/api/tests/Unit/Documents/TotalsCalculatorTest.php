<?php

namespace Tests\Unit\Documents;

use App\Modules\ComplianceEngine\Contracts\Canonical\TaxSubtotal;
use App\Modules\Documents\Domain\Calculation\AllowanceChargeInput;
use App\Modules\Documents\Domain\Calculation\CalculationFailed;
use App\Modules\Documents\Domain\Calculation\CalculationPolicy;
use App\Modules\Documents\Domain\Calculation\LineInput;
use App\Modules\Documents\Domain\Calculation\VatStrategy;
use App\Modules\Documents\Domain\Services\TotalsCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TotalsCalculatorTest extends TestCase
{
    private TotalsCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new TotalsCalculator;
    }

    #[Test]
    public function simple_standard_rated_invoice(): void
    {
        $result = $this->calculator->calculate([$this->line('2', '50.00')], [], $this->policy());

        $this->assertSame([
            'line_extension' => '100.00', 'allowances' => '0.00', 'charges' => '0.00', 'tax_exclusive' => '100.00',
            'tax' => '15.00', 'tax_inclusive' => '115.00', 'prepaid' => '0.00', 'payable' => '115.00',
        ], $result->totals->toArray());
        $this->assertSame('15.00', (string) $result->lines[0]->vatAmount);
        $this->assertSame('115.00', (string) $result->lines[0]->totalInclVat);
    }

    #[Test]
    public function amounts_are_rounded_half_up_to_the_policy_scale(): void
    {
        $result = $this->calculator->calculate([$this->line('1', '0.125')], [], $this->policy());

        $this->assertSame('0.13', (string) $result->lines[0]->netAmount);
        $this->assertSame('0.02', (string) $result->lines[0]->vatAmount); // 0.0195
    }

    #[Test]
    public function line_gross_and_line_allowance_are_rounded_separately(): void
    {
        // XML Implementation Standard v1.2 §9.3: round(10.005) - round(0.004) = 10.01 - 0.00,
        // not round(10.005 - 0.004) = 10.00.
        $result = $this->calculator->calculate([$this->line('1', '10.005', discount: '0.004')], [], $this->policy());

        $this->assertSame('10.01', (string) $result->lines[0]->netAmount);
    }

    #[Test]
    public function quantities_and_prices_keep_full_precision_until_rounding(): void
    {
        $result = $this->calculator->calculate([$this->line('3', '33.333333')], [], $this->policy());

        $this->assertSame('100.00', (string) $result->lines[0]->netAmount); // 99.999999
    }

    #[Test]
    public function vat_strategy_changes_how_category_vat_is_rounded(): void
    {
        $lines = [$this->line('1', '0.10'), $this->line('1', '0.10'), $this->line('1', '0.10')];

        $perLine = $this->calculator->calculate($lines, [], $this->policy(VatStrategy::PerLine));
        $perCategory = $this->calculator->calculate($lines, [], $this->policy(VatStrategy::PerCategory));

        $this->assertSame('0.06', (string) $perLine->totals->tax);      // 3 x round(0.015)
        $this->assertSame('0.05', (string) $perCategory->totals->tax);  // round(0.045)
        $this->assertSame('0.30', (string) $perCategory->taxSubtotals[0]->taxableAmount);
    }

    #[Test]
    public function multiple_categories_and_rates_get_separate_subtotals_in_stable_order(): void
    {
        $result = $this->calculator->calculate([
            $this->line('1', '10.00', 'Z', '0', exemptionText: 'Export of goods'),
            $this->line('1', '100.00'),
            $this->line('1', '50.00', 'S', '5'),
        ], [], $this->policy());

        $this->assertSame(
            [
                ['category' => 'S', 'rate' => '15', 'taxable_amount' => '100.00', 'tax_amount' => '15.00', 'exemption_reason_code' => null, 'exemption_reason_text' => null],
                ['category' => 'S', 'rate' => '5', 'taxable_amount' => '50.00', 'tax_amount' => '2.50', 'exemption_reason_code' => null, 'exemption_reason_text' => null],
                ['category' => 'Z', 'rate' => '0', 'taxable_amount' => '10.00', 'tax_amount' => '0.00', 'exemption_reason_code' => null, 'exemption_reason_text' => 'Export of goods'],
            ],
            array_map(fn (TaxSubtotal $s) => $s->toArray(), $result->taxSubtotals),
        );
        $this->assertSame('17.50', (string) $result->totals->tax);
        $this->assertSame('177.50', (string) $result->totals->taxInclusive);
    }

    #[Test]
    public function document_allowances_and_charges_adjust_the_taxable_base(): void
    {
        $result = $this->calculator->calculate(
            [$this->line('1', '200.00')],
            [
                new AllowanceChargeInput(false, BigDecimal::of('20.00'), 'S', BigDecimal::of('15'), 'Loyalty discount'),
                new AllowanceChargeInput(true, BigDecimal::of('10.00'), 'S', BigDecimal::of('15'), 'Delivery'),
            ],
            $this->policy(),
        );

        $this->assertSame('190.00', (string) $result->totals->taxExclusive);
        $this->assertSame('28.50', (string) $result->totals->tax);
        $this->assertSame('190.00', (string) $result->taxSubtotals[0]->taxableAmount);
        $this->assertSame('3.00', (string) $result->allowanceCharges[0]->vatAmount);
    }

    #[Test]
    public function line_discount_is_applied_before_vat(): void
    {
        $result = $this->calculator->calculate([$this->line('4', '25.00', discount: '10.00')], [], $this->policy());

        $this->assertSame('90.00', (string) $result->lines[0]->netAmount);
        $this->assertSame('13.50', (string) $result->lines[0]->vatAmount);
    }

    #[Test]
    public function prepaid_amount_reduces_the_payable_amount(): void
    {
        $result = $this->calculator->calculate([$this->line('1', '100.00')], [], $this->policy(), BigDecimal::of('15'));

        $this->assertSame('115.00', (string) $result->totals->taxInclusive);
        $this->assertSame('100.00', (string) $result->totals->payable);
    }

    #[Test]
    public function inconsistent_input_is_reported_with_every_problem_at_once(): void
    {
        try {
            $this->calculator->calculate(
                [
                    $this->line('1', '10.00', discount: '11.00'),
                    $this->line('1', '5.00', 'Z', '0', exemptionText: 'Export'),
                    $this->line('1', '5.00', 'Z', '0', exemptionText: 'Something else'),
                ],
                [new AllowanceChargeInput(false, BigDecimal::of('50.00'), 'Z', BigDecimal::of('0'))],
                $this->policy(),
                BigDecimal::of('1000'),
            );
            $this->fail('Expected CalculationFailed');
        } catch (CalculationFailed $e) {
            // Both S (negative line) and Z (allowance larger than base) end up negative.
            $this->assertEqualsCanonicalizing(
                ['LINE_DISCOUNT_EXCEEDS_GROSS', 'EXEMPTION_REASON_CONFLICT', 'CATEGORY_TAXABLE_NEGATIVE', 'CATEGORY_TAXABLE_NEGATIVE', 'PREPAID_EXCEEDS_TOTAL'],
                array_column($e->errors, 'code'),
            );
        }
    }

    #[Test]
    public function the_same_input_always_gives_the_same_result(): void
    {
        $lines = [$this->line('1.5', '19.99'), $this->line('2', '0.333', 'S', '5')];

        $first = $this->calculator->calculate($lines, [], $this->policy());
        $second = $this->calculator->calculate($lines, [], $this->policy());

        $this->assertEquals($first, $second);
    }

    private function policy(VatStrategy $strategy = VatStrategy::PerLine): CalculationPolicy
    {
        return new CalculationPolicy(2, RoundingMode::HalfUp, $strategy);
    }

    private function line(string $quantity, string $price, string $category = 'S', string $rate = '15', ?string $discount = null, ?string $exemptionText = null): LineInput
    {
        return new LineInput(
            name: 'Item',
            quantity: BigDecimal::of($quantity),
            unitPrice: BigDecimal::of($price),
            vatCategory: $category,
            vatRate: BigDecimal::of($rate),
            discount: $discount === null ? null : BigDecimal::of($discount),
            exemptionReasonText: $exemptionText,
        );
    }
}
