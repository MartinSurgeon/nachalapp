<?php

namespace App\Support;

/**
 * The id of an attendance list, worked out from its name and date. Phones make
 * the same id (resources/js/attendance.js), so "Sunday service" on one day is one
 * list however many phones start it.
 */
class GatheringId
{
    public static function for(string $title, string $heldOn): string
    {
        $key = $heldOn.'|'.preg_replace('/\s+/', ' ', mb_strtolower(trim($title)));
        // JavaScript strings are UTF-16, so hash the same code units it does.
        $units = array_values(unpack('v*', mb_convert_encoding($key, 'UTF-16LE', 'UTF-8')));

        $hex = '';
        foreach ([1, 2, 3, 4] as $seed) {
            $h = (0x811C9DC5 ^ $seed) & 0xFFFFFFFF;
            foreach ($units as $unit) {
                $h = self::mul($h ^ $unit, 0x01000193);
            }
            $h ^= $h >> 16;
            $h = self::mul($h, 0x85EBCA6B);
            $h ^= $h >> 13;
            $h = self::mul($h, 0xC2B2AE35);
            $h ^= $h >> 16;
            $hex .= str_pad(dechex($h), 8, '0', STR_PAD_LEFT);
        }

        $variant = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-8'.substr($hex, 13, 3).'-'.$variant.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    /** 32-bit multiply that wraps like JavaScript's Math.imul (unsigned result). */
    private static function mul(int $a, int $b): int
    {
        $a &= 0xFFFFFFFF;
        $low = ($a & 0xFFFF) * $b;
        $high = (($a >> 16) * $b) & 0xFFFF;

        return ($low + ($high << 16)) & 0xFFFFFFFF;
    }
}
