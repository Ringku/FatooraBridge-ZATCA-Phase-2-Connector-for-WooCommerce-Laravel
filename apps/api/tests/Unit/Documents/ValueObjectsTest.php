<?php

namespace Tests\Unit\Documents;

use App\Modules\Documents\Domain\ValueObjects\CurrencyCode;
use App\Modules\Documents\Domain\ValueObjects\DocumentNumber;
use App\Modules\Documents\Domain\ValueObjects\VatNumber;
use App\Support\Math\Decimal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ValueObjectsTest extends TestCase
{
    #[Test]
    public function currency_codes_are_normalised_and_checked(): void
    {
        $this->assertSame('SAR', (new CurrencyCode(' sar '))->value);
        $this->assertTrue((new CurrencyCode('SAR'))->isSar());

        $this->expectException(InvalidArgumentException::class);
        new CurrencyCode('SR');
    }

    #[Test]
    public function document_numbers_reject_unsafe_characters(): void
    {
        $this->assertSame('INV/2026-0001', (string) new DocumentNumber(' INV/2026-0001 '));

        foreach (['', '-INV', str_repeat('A', 65), 'INV 1', 'INV<1>'] as $bad) {
            try {
                new DocumentNumber($bad);
                $this->fail("Accepted '{$bad}'");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function vat_number_format_comes_from_configuration(): void
    {
        $this->assertSame('310122393500003', (new VatNumber('310 122 393 500 003'))->value);
        $this->assertFalse(VatNumber::matches('123456789012345'));

        config(['fatoora.validation.vat_number_pattern' => '/^\d{15}$/']);
        $this->assertTrue(VatNumber::matches('123456789012345'));
    }

    #[Test]
    public function decimals_must_be_strings_within_scale(): void
    {
        $this->assertSame('12.345', (string) Decimal::parse('12.345', 3));
        $this->assertSame('7', (string) Decimal::parse(7, 2));

        $this->assertFalse(Decimal::isValid(1.5, 2), 'floats are never accepted');
        $this->assertFalse(Decimal::isValid('1.234', 2));
        $this->assertFalse(Decimal::isValid('1e5', 2));
        $this->assertFalse(Decimal::isValid('1,5', 2));
        $this->assertFalse(Decimal::isValid(' 1', 2));
    }
}
