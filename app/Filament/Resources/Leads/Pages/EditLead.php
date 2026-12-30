<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Resources\Leads\LeadResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditLead extends EditRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->disabled(fn () => $this->mustBeKept())
                ->tooltip(fn () => $this->mustBeKept() ? 'Leads with call or meeting notes, answers or documents cannot be deleted.' : null)
                ->modalDescription('This permanently deletes the lead with its contact persons and planned contacts, unless it was converted to a client.'),
        ];
    }

    /** The history of a converted lead stays with its client, except for the questions, which are only on the lead. */
    private function mustBeKept(): bool
    {
        return $this->getRecord()->client_id ? $this->getRecord()->questions()->exists() : $this->getRecord()->hasHistory();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
