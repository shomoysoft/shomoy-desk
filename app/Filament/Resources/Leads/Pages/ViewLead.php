<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Actions\ScheduleActions;
use App\Filament\Resources\Leads\LeadResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

/** The lead overview, with everything we know about the lead. */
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
            LeadActions::status($this->getRecord()),
            LeadActions::call(),
            InteractionActions::noAnswer(),
            ScheduleActions::plan(),
            LeadActions::copy(),
            ActionGroup::make([
                LeadActions::convert(),
                EditAction::make()->label('Edit everything')->color('gray'),
                LeadActions::handOver()->after(fn () => $this->dispatch('profile-updated')),
                LeadActions::share()->after(fn () => $this->dispatch('profile-updated')),
                LeadActions::whatsappChat(),
                LeadActions::messengerChat(),
            ])->button()->label('More')->color('gray'),
        ];
    }

    /** The history and documents are separate components that can change the lead. */
    #[On('profile-updated')]
    public function refreshLead(): void
    {
        $this->getRecord()->refresh();
    }
}
