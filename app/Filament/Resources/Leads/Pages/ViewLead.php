<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Leads\LeadResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

/** The lead profile, with tabs for everything we know about the lead. */
class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->label();
    }

    /** Status and follow-up stay visible on every tab. */
    public function getSubheading(): string
    {
        $lead = $this->getRecord();

        return $lead->stage->getLabel().($lead->next_follow_up_date
            ? ' · '.($lead->isFollowUpOverdue() ? 'Overdue since ' : 'Follow-up ').$lead->next_follow_up_date->format('d M Y')
            : '');
    }

    protected function getHeaderActions(): array
    {
        return [
            InteractionActions::add()->after(fn () => $this->dispatch('profile-updated')),
            LeadActions::convert(),
            LeadActions::changeStatus()->after(fn () => $this->dispatch('profile-updated')),
            ActionGroup::make([
                LeadActions::whatsappSummary(),
                LeadActions::uploadFiles()->after(fn () => $this->dispatch('profile-updated')),
                EditAction::make(),
            ])->button()->label('More')->color('gray'),
        ];
    }

    /** The tabs are separate components that can change the lead. */
    #[On('profile-updated')]
    public function refreshLead(): void
    {
        $this->getRecord()->refresh();
    }
}
