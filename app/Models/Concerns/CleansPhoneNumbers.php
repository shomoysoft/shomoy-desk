<?php

namespace App\Models\Concerns;

use App\Support\PhoneNumber;

/** Saves phone numbers in one style, whichever form they come from. A number that cannot be read stays as it was typed. */
trait CleansPhoneNumbers
{
    /** Country for a number that is written without a country code. */
    abstract protected function numberCountry(): ?string;

    public static function bootCleansPhoneNumbers(): void
    {
        static::saving(function (self $record) {
            foreach (['phone', 'whatsapp'] as $column) {
                if (filled($record->{$column}) && $record->isDirty($column)) {
                    $record->{$column} = PhoneNumber::international($record->{$column}, $record->numberCountry()) ?? trim($record->{$column});
                }
            }
        });
    }
}
