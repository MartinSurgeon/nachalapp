<?php

namespace App\Support\Sms;

/**
 * How long a text message is, in the units phone networks charge for.
 *
 * Plain letters (the GSM alphabet) fit 160 to a text, or 153 a part when a
 * message is split. One character outside it, such as ɛ, ɔ or an emoji, turns
 * the whole message into Unicode: 70 to a text, or 67 a part.
 * resources/js/sms.js does the same on the phone, for the live counter.
 */
final class SmsText
{
    /** Written in a message, it becomes each person's first name. */
    public const NAME = '{name}';

    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    // These take two characters' room each.
    private const GSM_EXTENDED = "^{}\\[~]|€\f";

    /** Phone keyboards type curly quotes and long dashes; plain ones keep a text in the cheaper alphabet. */
    public static function tidy(string $text): string
    {
        $text = strtr($text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2032}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-',
            "\u{2026}" => '...',
            "\u{00A0}" => ' ', "\u{2007}" => ' ', "\u{202F}" => ' ',
            "\r\n" => "\n", "\t" => ' ',
        ]);

        // Characters a text can't carry at all.
        $text = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000E}-\x{001F}\x{007F}\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? '';

        return trim($text);
    }

    public static function isGsm(string $text): bool
    {
        foreach (mb_str_split($text) as $char) {
            if (! str_contains(self::GSM_BASIC, $char) && ! str_contains(self::GSM_EXTENDED, $char)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{unicode: bool, length: int, parts: int, per_part: int}
     */
    public static function measure(string $text, bool $forceUnicode = false): array
    {
        $unicode = $forceUnicode || ! self::isGsm($text);

        if ($unicode) {
            // Counted in UTF-16 units, so an emoji takes two.
            $length = intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
            [$single, $part] = [70, 67];
        } else {
            $length = 0;
            foreach (mb_str_split($text) as $char) {
                $length += str_contains(self::GSM_EXTENDED, $char) ? 2 : 1;
            }
            [$single, $part] = [160, 153];
        }

        $parts = $length === 0 ? 0 : ($length <= $single ? 1 : (int) ceil($length / $part));

        return ['unicode' => $unicode, 'length' => $length, 'parts' => $parts, 'per_part' => $length <= $single ? $single : $part];
    }

    public static function usesName(string $text): bool
    {
        return str_contains($text, self::NAME);
    }

    /** The text one person receives. */
    public static function forPerson(string $text, string $firstName): string
    {
        return str_replace(self::NAME, $firstName, $text);
    }
}
