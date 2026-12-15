<?php

namespace Tests\Unit;

use App\Support\Sms\SmsText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmsTextTest extends TestCase
{
    public static function lengths(): array
    {
        return [
            'empty' => ['', false, 0, 0],
            'one plain text' => [str_repeat('a', 160), false, 160, 1],
            'just over' => [str_repeat('a', 161), false, 161, 2],
            'two full parts' => [str_repeat('a', 306), false, 306, 2],
            'three parts' => [str_repeat('a', 307), false, 307, 3],
            'brackets take two' => ['[a]', false, 5, 1],
            'euro takes two' => ['€5', false, 3, 1],
            // é and à are in the GSM alphabet; ë is not, so the whole text goes as Unicode.
            'accented letters' => ['Café à Noël', true, 11, 1],
            'accents in the alphabet' => ['Café à', false, 6, 1],
            'twi letters' => ['Ɛte sɛn?', true, 8, 1],
            'unicode one text' => ['ɛ'.str_repeat('a', 69), true, 70, 1],
            'unicode two' => ['ɛ'.str_repeat('a', 70), true, 71, 2],
            'unicode three' => ['ɛ'.str_repeat('a', 134), true, 135, 3],
            'emoji takes two' => ['🙏', true, 2, 1],
        ];
    }

    #[DataProvider('lengths')]
    public function test_it_counts_texts_the_way_networks_charge(string $text, bool $unicode, int $length, int $parts): void
    {
        $measured = SmsText::measure($text);

        $this->assertSame($unicode, $measured['unicode'], 'unicode');
        $this->assertSame($length, $measured['length'], 'length');
        $this->assertSame($parts, $measured['parts'], 'parts');
    }

    public function test_plain_punctuation_replaces_what_phone_keyboards_type(): void
    {
        $this->assertSame("It's \"Sunday\" - 9am...", SmsText::tidy("It’s “Sunday” — 9am…"));
        $this->assertTrue(SmsText::isGsm(SmsText::tidy("It’s “Sunday” — 9am…")));
        $this->assertSame("Line one\nLine two", SmsText::tidy("  Line one\r\nLine two\u{200B} "));
    }

    public function test_the_name_is_filled_in_for_each_person(): void
    {
        $this->assertTrue(SmsText::usesName('Hello {name}!'));
        $this->assertSame('Hello Ama! Bye Ama', SmsText::forPerson('Hello {name}! Bye {name}', 'Ama'));
        $this->assertFalse(SmsText::usesName('Hello everyone'));
    }
}
