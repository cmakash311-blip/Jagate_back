<?php

namespace App\Core\Support;

/**
 * Exact integer-paise monetary calculations using bcmath (no floating-point math).
 */
final class Money
{
    public static function toPaise(string|int $rupees): int
    {
        $normalized = trim((string) $rupees);
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $normalized)) {
            throw new \InvalidArgumentException('Invalid INR amount format.');
        }

        return (int) bcmul($normalized, '100', 0);
    }

    public static function toRupeesString(int $paise): string
    {
        return bcdiv((string) $paise, '100', 2);
    }

    public static function formatInr(int $paise): string
    {
        return '₹'.number_format((float) self::toRupeesString($paise), 2, '.', ',');
    }

    /**
     * Calculate tax in paise from basis points (e.g., 1800 bps = 18.00% GST), rounded half-up.
     */
    public static function calculateTaxPaise(int $taxablePaise, int $rateBps): int
    {
        if ($taxablePaise <= 0 || $rateBps <= 0) {
            return 0;
        }

        $numerator = bcmul((string) $taxablePaise, (string) $rateBps, 0);
        // Round half-up: (numerator + 5000) / 10000
        return (int) bcdiv(bcadd($numerator, '5000', 0), '10000', 0);
    }

    /**
     * Monthly equivalent in paise for MRR calculation.
     */
    public static function yearlyToMonthlyEquivalentPaise(int $yearlyPaise): int
    {
        if ($yearlyPaise <= 0) {
            return 0;
        }

        return (int) bcdiv((string) $yearlyPaise, '12', 0);
    }
}
