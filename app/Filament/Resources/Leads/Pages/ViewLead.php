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

    /** Status and next task stay visible on every tab. */
    public function getSubheading(): string
    {
        $lead = $this->getRecord();

        return $lead->stage->getLabel().match (true) {
            $lead->isFollowUpOverdue() => ' · Overdue since '.$lead->nextTask->due_at->format('d M Y'),
            (bool) $lead->nextTask => ' · Next task '.$lead->nextTask->due_at->format('d M Y'),
            $lead->stage->isOpen() => ' · No next task',
            default => '',
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            InteractionActions::add()->after(fn () => $this->dispatch('profile-updated')),
            LeadActions::convert(),
            LeadActions::changeStatus()->after(fn () => $this->dispatch('profile-updated')),
            ActionGroup::make([
                InteractionActions::planMeeting()->after(fn () => $this->dispatch('profile-updated')),
                LeadActions::handOver()->after(fn () => $this->dispatch('profile-updated')),
                LeadActions::share()->after(fn () => $this->dispatch('profile-updated')),
                LeadActions::whatsappSummary(),
                LeadActions::messengerChat(),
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
