<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    private const CACHE_KEY = 'settings.all';

    /** Company profile defaults, used until they are changed on the Settings page. */
    public const DEFAULTS = [
        'company_name' => 'Shomoysoft',
        'company_tagline' => 'Software & Web Solutions',
        'company_address' => 'Dhaka, Bangladesh',
        'company_phone' => '',
        'company_email' => '',
        'company_website' => '',
        'logo' => null,
        'brand_color' => '#1E3A8A',
        'bank_details' => '',
        'mobile_banking' => '',
        'signatory_name' => '',
        'signatory_title' => 'Managing Director',
        'signature' => null,
        'proposal_terms' => "1. Prices are in Bangladeshi Taka (BDT).\n2. Work begins after the first payment is received.\n3. Domain and hosting charges are not included unless stated.\n4. Any change outside the agreed scope will be quoted separately.",
        'invoice_terms' => 'Please make the payment by the due date and mention the invoice number as the payment reference.',
        'payment_due_days' => '7',
    ];

    public static function allCached(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn () => static::query()->pluck('value', 'key')->all());
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = static::allCached()[$key] ?? null;

        return filled($value) ? $value : ($default ?? self::DEFAULTS[$key] ?? null);
    }

    public static function put(array $values): void
    {
        foreach ($values as $key => $value) {
            static::updateOrCreate(['key' => $key], ['value' => $value]);
        }

        Cache::forget(self::CACHE_KEY);
    }
}
