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
                ->tooltip(fn () => $this->mustBeKept() ? 'Leads with interactions, tasks, questions, requirements or documents cannot be deleted. Change the status to Lost instead.' : null)
                ->modalDescription('This permanently deletes the lead with its contacts and planned follow-ups, unless it was converted to a client.'),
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
