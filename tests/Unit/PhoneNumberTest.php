<?php

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    /** @return array<int, array{string|null, string, string|null}> Typed, chosen country, saved */
    public static function numbers(): array
    {
        return [
            ['01711111111', 'BD', '+8801711111111'],
            ['01711-111 111', 'BD', '+8801711111111'],
            ['1711111111', 'BD', '+8801711111111'],
            ['+88 01711111111', 'BD', '+8801711111111'],
            ['88 01711 111111', 'BD', '+8801711111111'],
            ['88-1711111111', 'BD', '+8801711111111'],
            ['+880 (0) 1711.111111', 'BD', '+8801711111111'],
            ["\u{202A}+880 1711-111111\u{202C}", 'BD', '+8801711111111'],
            ['008801711111111', 'GB', '+8801711111111'],
            ['০১৭১১১১১১১১', 'BD', '+8801711111111'],
            ['02-9881234', 'BD', '+88029881234'],
            ['07911 123456', 'GB', '+447911123456'],
            ['+44 (0)7911 123456', 'BD', '+447911123456'],
            ['(415) 555-2671', 'US', '+14155552671'],
            ['1 415 555 2671', 'US', '+14155552671'],
            ['9198765432', 'IN', '+919198765432'],
            ['91 98765 43210', 'IN', '+919876543210'],
            ['050 123 4567', 'AE', '+971501234567'],
            ['+971 50 123 4567', 'BD', '+971501234567'],
            ['6591234567', 'SG', '+6591234567'],
            ['06 12345678', 'IT', '+390612345678'],
            ['8 912 345-67-89', 'RU', '+79123456789'],
            // Not one complete number.
            ['0171111111', 'BD', null],
            ['017111111112', 'BD', null],
            ['971501234567', 'BD', null],
            ['01711111111, 01822222222', 'BD', null],
            ['01711111111 / 01822222222', 'BD', null],
            ['02-9881234 ext 12', 'BD', null],
            ['+999 123456789', 'BD', null],
            ['Karim', 'BD', null],
            [null, 'BD', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_a_number_is_saved_with_its_country_code(?string $typed, string $country, ?string $saved): void
    {
        $this->assertSame($saved, PhoneNumber::international($typed, $country));
        // Cleaning it again changes nothing, whatever the country is.
        $this->assertSame($saved, PhoneNumber::international($saved, 'US'));
    }

    public function test_the_country_is_read_from_a_number_with_a_country_code(): void
    {
        $expected = [
            '+8801711111111' => 'BD', '+447911123456' => 'GB', '+14155552671' => 'US', '+14165552671' => 'CA', '+18765552671' => 'JM',
            '+971501234567' => 'AE', '+77012345678' => 'KZ', '+79123456789' => 'RU', '01711111111' => null,
        ];

        $this->assertSame($expected, collect($expected)->map(fn (?string $country, string $number) => PhoneNumber::country($number))->all());
    }

    public function test_a_searched_number_is_cleaned_like_a_saved_one(): void
    {
        $this->assertSame(['1711111111', '8801711111111', '7911123456', 'Karim 01711', '0', null], array_map(
            PhoneNumber::searchTerm(...), ['01711-111111', '+880 1711 111111', '07911 123456', 'Karim 01711', '0', null],
        ));
    }
}
