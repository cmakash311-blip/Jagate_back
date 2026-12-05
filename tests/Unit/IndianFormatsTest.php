<?php

namespace Tests\Unit;

use App\Core\Support\IndianFormats;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class IndianFormatsTest extends TestCase
{
    public function test_normalizes_indian_mobile_numbers(): void
    {
        $this->assertSame('+919876543210', IndianFormats::normalizeMobile('9876543210'));
        $this->assertSame('+919876543210', IndianFormats::normalizeMobile('09876543210'));
        $this->assertSame('+919876543210', IndianFormats::normalizeMobile('+91 98765-43210'));
    }

    public function test_rejects_invalid_indian_mobile_number(): void
    {
        $this->expectException(InvalidArgumentException::class);
        IndianFormats::normalizeMobile('1234567890');
    }

    public function test_masks_phone_and_email(): void
    {
        $this->assertSame('*********3210', IndianFormats::maskPhone('+919876543210'));
        $this->assertSame('ad***@jagate.in', IndianFormats::maskEmail('admin@jagate.in'));
    }

    public function test_validates_indian_pin_pan_and_gst(): void
    {
        $this->assertSame(1, preg_match(IndianFormats::PIN_CODE_REGEX, '400001'));
        $this->assertSame(0, preg_match(IndianFormats::PIN_CODE_REGEX, '040001'));
        $this->assertSame(1, preg_match(IndianFormats::PAN_REGEX, 'ABCDE1234F'));
        $this->assertSame(1, preg_match(IndianFormats::GST_REGEX, '27ABCDE1234F1Z5'));
    }
}
