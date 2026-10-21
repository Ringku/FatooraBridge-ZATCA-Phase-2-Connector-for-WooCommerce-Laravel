<?php

namespace App\Modules\Documents\Domain\Calculation;

use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * How amounts are rounded and how VAT is aggregated. Supplied from configuration today
 * and from the active compliance version later (register item Z-XML-04).
 */
final readonly class CalculationPolicy
{
    public function __construct(
        public int $scale,
        public RoundingMode $rounding,
        public VatStrategy $vatStrategy,
    ) {}

    public static function fromConfig(): self
    {
        $config = config('fatoora.calculation');

        return new self(
            scale: (int) $config['scale'],
            rounding: match ($config['rounding']) {
                'half_up' => RoundingMode::HalfUp,
                'half_even' => RoundingMode::HalfEven,
                'half_down' => RoundingMode::HalfDown,
                default => throw new InvalidArgumentException("Unsupported rounding mode '{$config['rounding']}'."),
            },
            vatStrategy: VatStrategy::from($config['vat_strategy']),
        );
    }

    /** @return array<string, string|int> */
    public function toArray(): array
    {
        return [
            'scale' => $this->scale,
            'rounding' => $this->rounding->name,
            'vat_strategy' => $this->vatStrategy->value,
        ];
    }
}
