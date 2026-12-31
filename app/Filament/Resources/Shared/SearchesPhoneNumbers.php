<?php

namespace App\Filament\Resources\Shared;

use App\Support\PhoneNumber;

/** Finds a number in a table, also when it is typed with spaces, dashes or the first 0. */
trait SearchesPhoneNumbers
{
    public function getTableSearch(): ?string
    {
        return PhoneNumber::searchTerm(parent::getTableSearch());
    }
}
