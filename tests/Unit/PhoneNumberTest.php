<?php

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    #[DataProvider('numbers')]
    public function test_numbers_are_stored_in_one_form(?string $typed, ?string $stored): void
    {
        $this->assertSame($stored, PhoneNumber::normalize($typed, '233'));
    }

    public static function numbers(): array
    {
        return [
            ['0241234567', '+233241234567'],
            ['024-123-4567', '+233241234567'],
            ['(024) 123 4567', '+233241234567'],
            ['+233 24 123 4567', '+233241234567'],
            ['233241234567', '+233241234567'],
            ['00233241234567', '+233241234567'],
            ['+233 (0)24 123 4567', '+233241234567'],
            ['+2330241234567', '+233241234567'],
            ['241234567', '+233241234567'],
            // A local number that happens to start with 233 is still local.
            ['0233456789', '+233233456789'],
            // Other countries, typed with + or 00.
            ['+234 803 123 4567', '+2348031234567'],
            ['0044 7700 900123', '+447700900123'],
            // Not phone numbers.
            ['', null],
            [null, null],
            ['12345', null],
            ['call me', null],
            ['+1234567890123456', null],
        ];
    }

    public function test_numbers_are_shown_the_way_people_write_them_locally(): void
    {
        $this->assertSame('024 123 4567', PhoneNumber::display('+233241234567', '233'));
        $this->assertSame('+2348031234567', PhoneNumber::display('+2348031234567', '233'));
        $this->assertNull(PhoneNumber::display(null, '233'));
    }
}
