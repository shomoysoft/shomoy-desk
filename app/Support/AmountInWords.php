<?php

namespace App\Support;

/**
 * Converts an amount to words using the South Asian system (thousand, lakh, crore),
 * e.g. 135000.50 → "One Lakh Thirty-Five Thousand Taka and Fifty Paisa Only".
 */
class AmountInWords
{
    private const ONES = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen',
    ];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    public static function taka(float|int|string $amount): string
    {
        $amount = round((float) $amount, 2);
        $taka = (int) floor($amount);
        $paisa = (int) round(($amount - $taka) * 100);

        $words = ($taka === 0 ? 'Zero' : self::convert($taka)).' Taka';

        if ($paisa > 0) {
            $words .= ' and '.self::convert($paisa).' Paisa';
        }

        return $words.' Only';
    }

    private static function convert(int $number): string
    {
        $parts = [];

        foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 100 => 'Hundred'] as $unit => $label) {
            if ($number >= $unit) {
                $count = intdiv($number, $unit);
                // Crores can exceed 99 — recurse so "150 crore" reads correctly.
                $parts[] = ($unit === 10000000 ? self::convert($count) : self::belowHundred($count)).' '.$label;
                $number %= $unit;
            }
        }

        if ($number > 0) {
            $parts[] = self::belowHundred($number);
        }

        return implode(' ', $parts);
    }

    private static function belowHundred(int $number): string
    {
        if ($number < 20) {
            return self::ONES[$number];
        }

        $ones = $number % 10;

        return self::TENS[intdiv($number, 10)].($ones ? '-'.self::ONES[$ones] : '');
    }
}
