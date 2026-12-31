<?php

namespace App\Support;

/** Phone numbers, typed in any style and kept as + and the country code, which can be dialled from every country. */
class PhoneNumber
{
    /** The longest number inside the country, for countries where it is certain. */
    private const NATIONAL_LENGTH = [
        'AE' => 9, 'AU' => 9, 'BD' => 10, 'BH' => 8, 'DK' => 8, 'GB' => 10, 'HK' => 8, 'IN' => 10, 'KW' => 8, 'LK' => 9, 'MV' => 7, 'NO' => 8,
        'NP' => 10, 'OM' => 8, 'PK' => 10, 'QA' => 8, 'SA' => 9, 'SG' => 8,
    ];

    /** Here the first 0 is part of the number. Elsewhere it is only dialled inside the country. */
    private const KEEPS_ZERO = ['CG', 'CI', 'GA', 'IT', 'SM'];

    /**
     * For example +8801711111111 for 01711-111111, 88 01711111111 and +880 1711 111111. Null when it is not one complete number.
     *
     * @param  string|null  $country  For a number without a country code
     */
    public static function international(?string $number, ?string $country = null): ?string
    {
        $country = isset(Country::DIAL_CODES[$country]) ? $country : Country::DEFAULT;
        $number = strtr((string) $number, array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range(0, 9)));

        // Two numbers, or a number with an extension.
        if (preg_match('/\d.*[a-z,;\/|&].*\d/is', $number) || preg_match('/\d.*\+/s', $number)) {
            return null;
        }

        $hasCode = static::hasCountryCode($number);
        $digits = preg_replace('/\D+/', '', $hasCode ? str_replace('(0)', '', $number) : $number);

        if ($hasCode) {
            $digits = preg_replace('/^00/', '', $digits);
        }

        // Bangladeshi numbers are often written with 88 instead of 880.
        if ($hasCode || $country === 'BD') {
            $digits = preg_replace('/^88(?=1[3-9]\d{8}$)/', '880', $digits);
        }

        if (! $hasCode && ! str_starts_with($digits, '0')) {
            $dial = Country::DIAL_CODES[$country];
            $hasCode = str_starts_with($digits, $dial) && strlen($digits) > ($dial === '1' ? 10 : self::NATIONAL_LENGTH[$country] ?? 10);
        }

        if ($hasCode) {
            $country = Country::ofDigits($digits, $country);

            if (! $country) {
                return null;
            }

            $digits = substr($digits, strlen(Country::DIAL_CODES[$country]));
        }

        $national = static::withoutTrunkPrefix($digits, $country);

        return static::isComplete($national, $country) ? '+'.Country::DIAL_CODES[$country].$national : null;
    }

    /** The country of a number that is written with + or 00. */
    public static function country(?string $number, ?string $preferred = null): ?string
    {
        $international = static::hasCountryCode((string) $number) ? static::international($number) : null;

        return $international ? Country::ofDigits(substr($international, 1), $preferred) : null;
    }

    /** To compare numbers that were written in a different style. */
    public static function key(?string $number): ?string
    {
        return static::international($number);
    }

    /** Numbers are saved without spaces and the first 0, so what someone searches for has to be cleaned in the same way. */
    public static function searchTerm(?string $search): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $search);

        return strlen($digits) >= 5 && preg_match('/^[\d\s+().-]+$/', $search) ? ltrim($digits, '0') : $search;
    }

    /** WhatsApp chat link. */
    public static function whatsappUrl(?string $number, ?string $message = null): string
    {
        $digits = preg_replace('/\D+/', '', static::international($number) ?? (string) $number);

        return "https://wa.me/{$digits}".($message ? '?text='.rawurlencode($message) : '');
    }

    private static function hasCountryCode(string $number): bool
    {
        // Numbers copied from a chat can start with invisible characters.
        return (bool) preg_match('/^[^\d+]*(\+[^\d]*[1-9]|\+?[^\d]*00[^\d]*[1-9])/', $number);
    }

    private static function withoutTrunkPrefix(string $digits, string $country): string
    {
        return match (true) {
            in_array($country, self::KEEPS_ZERO, true) => $digits,
            in_array($country, ['RU', 'KZ'], true) && strlen($digits) === 11 => preg_replace('/^8/', '', $digits),
            $country === 'HU' => preg_replace('/^06/', '', $digits),
            default => preg_replace('/^0/', '', $digits),
        };
    }

    private static function isComplete(string $national, string $country): bool
    {
        $dial = Country::DIAL_CODES[$country];
        $length = strlen($national);

        return match (true) {
            $dial === '1', $dial === '7' => $length === 10,
            $country === 'BD' && str_starts_with($national, '1') => (bool) preg_match('/^1[3-9]\d{8}$/', $national),
            default => $length >= 5 && $length <= (self::NATIONAL_LENGTH[$country] ?? 15 - strlen($dial)),
        };
    }
}
