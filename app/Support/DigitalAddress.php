<?php

namespace App\Support;

/**
 * Ghana Post GPS digital addresses, such as GA-123-4567: two letters for the region and district,
 * then the area's 3 or 4 digits, then 4 digits for the spot. Stored one way however it was typed
 * ("ga1234567", "GA 123 4567"), so the same address always looks the same.
 */
final class DigitalAddress
{
    public static function normalize(?string $input): ?string
    {
        $compact = strtoupper((string) preg_replace('/[\s\-.]+/', '', (string) $input));
        if (! preg_match('/^([A-Z]{2})(\d{3,4})(\d{4})$/', $compact, $parts)) {
            return null;
        }

        return "{$parts[1]}-{$parts[2]}-{$parts[3]}";
    }
}
