<?php

namespace App\Core\Support;

final class IndianFormats
{
    public const MOBILE_REGEX = '/^(?:\+91|91|0)?[6-9]\d{9}$/';
    public const PIN_CODE_REGEX = '/^[1-9]\d{5}$/';
    public const PAN_REGEX = '/^[A-Z]{5}\d{4}[A-Z]$/';
    public const GST_REGEX = '/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    public static function normalizeMobile(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (! preg_match('/^[6-9]\d{9}$/', $digits)) {
            throw new \InvalidArgumentException('Invalid Indian mobile number.');
        }

        return '+91'.$digits;
    }

    public static function maskPhone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        $len = strlen($phone);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', $len - 4).substr($phone, -4);
    }

    public static function maskEmail(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $visible = substr($local, 0, min(2, strlen($local)));

        return $visible.str_repeat('*', max(1, strlen($local) - strlen($visible))).'@'.$domain;
    }
}
