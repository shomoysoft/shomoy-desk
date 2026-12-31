<?php

namespace App\Filament\Actions;

use App\Models\Activity;
use App\Models\Lead;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Js;

/** Copies the complete text of a record in the browser, also when the page shows only the start of it. */
class CopyAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->icon(Heroicon::OutlinedClipboardDocument)
            ->color('gray')
            ->alpineClickHandler(fn (Lead|Activity $record) => 'window.navigator.clipboard.writeText('.Js::from($record->plainText()).')'
                .".then(() => \$tooltip('Copied', { theme: \$store.theme, timeout: 2000 }))");
    }
}
