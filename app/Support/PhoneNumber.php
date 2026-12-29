<?php

namespace App\Support;

/** Bangladeshi and international phone numbers, written in any style. */
class PhoneNumber
{
    /** The last ten digits, so 01711…, +880 1711… and 01711-… are the same number. Null when it is too short. */
    public static function key(?string $number): ?string
    {
        $digits = mb_substr(preg_replace('/\D+/', '', (string) $number), -10);

        return strlen($digits) === 10 ? $digits : null;
    }

    /** WhatsApp chat link; local numbers (01…) get the Bangladesh country code. */
    public static function whatsappUrl(?string $number, ?string $message = null): string
    {
        $number = preg_replace('/\D+/', '', (string) $number);
        $number = preg_replace('/^00/', '', $number);
        $number = preg_replace('/^0(?=1\d{9}$)/', '880', $number);

        return "https://wa.me/{$number}".($message ? '?text='.rawurlencode($message) : '');
    }
}
