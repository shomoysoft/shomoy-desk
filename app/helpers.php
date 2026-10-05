<?php

use App\Models\Setting;

if (! function_exists('setting')) {
    function setting(string $key, mixed $default = null): mixed
    {
        return Setting::get($key, $default);
    }
}

if (! function_exists('taka')) {
    /** "৳17,500" for the UI; PDFs use bdt() because DomPDF fonts have no Taka glyph. */
    function taka(float|int|string|null $amount, int $decimals = 0): string
    {
        return '৳'.number_format((float) $amount, $decimals);
    }
}

if (! function_exists('bdt')) {
    function bdt(float|int|string|null $amount, int $decimals = 2): string
    {
        return 'BDT '.number_format((float) $amount, $decimals);
    }
}
