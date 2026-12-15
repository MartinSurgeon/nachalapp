<?php

namespace App\Support;

/**
 * Phone numbers are how people sign in, and people type them in many ways:
 * "024 123 4567", "0241234567", "+233 24 123 4567", "00233241234567", "+233 (0)24 123 4567".
 * Everything is stored and compared in one form (E.164): "+233241234567".
 *
 * Local numbers (starting with 0, or without a country code) use the country
 * code in config/nachal.php (NACHAL_PHONE_COUNTRY_CODE in .env).
 */
class PhoneNumber
{
    public static function normalize(?string $input, ?string $countryCode = null): ?string
    {
        $countryCode ??= self::countryCode();
        $raw = str_replace('(0)', '', trim((string) $input));

        if ($raw === '' || preg_match('/[a-z]/i', $raw)) {
            return null;
        }

        $international = str_starts_with($raw, '+');
        $digits = (string) preg_replace('/\D+/', '', $raw);

        if (! $international) {
            if (str_starts_with($digits, '00')) {
                $digits = substr($digits, 2);
            } elseif (str_starts_with($digits, '0')) {
                $digits = $countryCode.substr($digits, 1);
            } elseif (! (str_starts_with($digits, $countryCode) && strlen($digits) > 10)) {
                // A local number typed without its leading 0, e.g. "241234567".
                $digits = $countryCode.$digits;
            }
        }

        // "+233 024…": drop the local 0 written after our own country code.
        if (str_starts_with($digits, $countryCode.'0')) {
            $digits = $countryCode.substr($digits, strlen($countryCode) + 1);
        }

        // Too short to be a real number at home (e.g. "12345"), or longer than any number allowed.
        if (str_starts_with($digits, $countryCode) && strlen($digits) - strlen($countryCode) < 7) {
            return null;
        }

        $length = strlen($digits);

        return $length >= 8 && $length <= 15 ? '+'.$digits : null;
    }

    /** How people write it at home: "+233241234567" → "024 123 4567". Other countries stay international. */
    public static function display(?string $e164, ?string $countryCode = null): ?string
    {
        if (! $e164) {
            return null;
        }

        $countryCode ??= self::countryCode();
        $prefix = '+'.$countryCode;

        if (! str_starts_with($e164, $prefix)) {
            return $e164;
        }

        $local = '0'.substr($e164, strlen($prefix));

        return strlen($local) === 10
            ? substr($local, 0, 3).' '.substr($local, 3, 3).' '.substr($local, 6)
            : $local;
    }

    private static function countryCode(): string
    {
        return ltrim((string) config('nachal.phone_country_code', '233'), '+');
    }
}
