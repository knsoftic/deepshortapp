<?php

namespace App\Support;

/**
 * WhatsApp numbers are the account login. They are stored in one form only:
 * "+" and the full international number, e.g. +923001234567.
 */
class Phone
{
    /**
     * "0300 1234567", "+92 300-1234567" and "00923001234567" all become +923001234567.
     * A number that starts with a single 0 gets the default country code (admin setting).
     */
    public static function normalize(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || ! preg_match('/^\+?[\d\s().-]+$/', $value)) {
            return null;
        }

        $plus = str_starts_with($value, '+');
        $digits = preg_replace('/\D/', '', $value);

        if (! $plus) {
            if (str_starts_with($digits, '00')) {
                $digits = substr($digits, 2);
            } elseif (str_starts_with($digits, '0')) {
                $digits = self::countryCode().substr($digits, 1);
            }
        }

        // E.164: 8 to 15 digits, never starting with 0.
        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? '+'.$digits : null;
    }

    public static function countryCode(): string
    {
        $code = preg_replace('/\D/', '', Settings::get('auth.country_code'));

        return $code !== '' ? $code : '92';
    }

    /** +923001234567 → +92 300 1234567 (for display only). */
    public static function display(?string $number): string
    {
        if ($number === null || $number === '') {
            return '';
        }
        $code = self::countryCode();
        if (str_starts_with($number, '+'.$code) && strlen($number) > strlen($code) + 4) {
            $rest = substr($number, strlen($code) + 1);

            return '+'.$code.' '.substr($rest, 0, 3).' '.substr($rest, 3);
        }

        return $number;
    }
}
