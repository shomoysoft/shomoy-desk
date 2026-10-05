<?php

namespace Tests\Unit;

use App\Support\AmountInWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmountInWordsTest extends TestCase
{
    public static function amounts(): array
    {
        return [
            [0, 'Zero Taka Only'],
            [17500, 'Seventeen Thousand Five Hundred Taka Only'],
            [35000, 'Thirty-Five Thousand Taka Only'],
            [135000, 'One Lakh Thirty-Five Thousand Taka Only'],
            [2550000, 'Twenty-Five Lakh Fifty Thousand Taka Only'],
            [15000000, 'One Crore Fifty Lakh Taka Only'],
            [1250.5, 'One Thousand Two Hundred Fifty Taka and Fifty Paisa Only'],
        ];
    }

    #[DataProvider('amounts')]
    public function test_it_spells_amounts_in_the_south_asian_system(float|int $amount, string $expected): void
    {
        $this->assertSame($expected, AmountInWords::taka($amount));
    }
}
