<?php

namespace Tests\Unit;

use App\Core\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_converts_rupees_to_paise_and_back_without_floats(): void
    {
        $this->assertSame(249900, Money::toPaise('2499.00'));
        $this->assertSame(105, Money::toPaise('1.05'));
        $this->assertSame('2499.00', Money::toRupeesString(249900));
        $this->assertSame('₹2,499.00', Money::formatInr(249900));
    }

    public function test_calculates_gst_tax_in_paise_with_half_up_rounding(): void
    {
        // 18% of ₹2,499.00 (249900 paise) = 44982 paise (₹449.82)
        $this->assertSame(44982, Money::calculateTaxPaise(249900, 1800));
        $this->assertSame(0, Money::calculateTaxPaise(0, 1800));
    }

    public function test_converts_yearly_to_monthly_equivalent(): void
    {
        $this->assertSame(208250, Money::yearlyToMonthlyEquivalentPaise(2499000));
    }

    public function test_rejects_invalid_rupee_format(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Money::toPaise('12.345');
    }
}
