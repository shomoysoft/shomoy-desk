<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Leads\LeadResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

/** The lead profile: requirements, contact, and tabs for papers, files and timeline. */
class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            LeadActions::logCall()->after(fn () => $this->dispatch('lead-updated')),
            LeadActions::uploadFiles(fn () => $this->getRecord())->color('gray')->after(fn () => $this->dispatch('lead-updated')),
            LeadActions::whatsappSummary(),
            LeadActions::convert(),
            ActionGroup::make([
                LeadActions::changeStage()->after(fn () => $this->dispatch('lead-updated')),
                EditAction::make(),
            ])->button()->label('More')->color('gray'),
        ];
    }

    /** The checklist and file tabs can move the stage forward. */
    #[On('lead-updated')]
    public function refreshLead(): void
    {
        $this->getRecord()->refresh();
    }
}
