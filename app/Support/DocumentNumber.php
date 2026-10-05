<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Yearly sequential numbers: PRJ-2026-001, SS-PROP-2026-001, SS-PI-2026-001, SS-RCPT-2026-001.
 */
class DocumentNumber
{
    public const PROJECT = 'PRJ';

    public const PROPOSAL = 'SS-PROP';

    public const PAYMENT_REQUEST = 'SS-PI';

    public const RECEIPT = 'SS-RCPT';

    public static function next(string $prefix, ?int $year = null): string
    {
        $year ??= (int) now()->format('Y');
        $key = "{$prefix}-{$year}";

        $value = DB::transaction(function () use ($key) {
            $row = DB::table('sequences')->where('key', $key)->lockForUpdate()->first();

            if (! $row) {
                DB::table('sequences')->insert(['key' => $key, 'value' => 1, 'created_at' => now(), 'updated_at' => now()]);

                return 1;
            }

            DB::table('sequences')->where('key', $key)->update(['value' => $row->value + 1, 'updated_at' => now()]);

            return $row->value + 1;
        });

        return sprintf('%s-%03d', $key, $value);
    }
}
