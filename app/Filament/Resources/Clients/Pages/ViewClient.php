<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Actions\InteractionActions;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\On;

/** The client profile, with tabs for everything we know about the client. */
class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->company_name;
    }

    /** Status and next follow-up stay visible on every tab. */
    public function getSubheading(): string
    {
        $next = $this->getRecord()->nextFollowUpAt();

        return $this->getRecord()->status->getLabel().' client'
            .($next ? ' · '.($next->isPast() ? 'Overdue since ' : 'Follow-up ').$next->format('d M Y') : '');
    }

    protected function getHeaderActions(): array
    {
        return [
            InteractionActions::add()->after(fn () => $this->dispatch('profile-updated')),
            Action::make('newProject')
                ->authorize(fn () => auth()->user()->can('create', Project::class))
                ->label('New project')
                ->icon(Heroicon::OutlinedPlus)
                ->url(fn () => ProjectResource::getUrl('create', ['client_id' => $this->getRecord()->getKey()])),
            EditAction::make(),
        ];
    }

    /** The tabs are separate components that can change the client. */
    #[On('profile-updated')]
    public function refreshClient(): void
    {
        $this->getRecord()->refresh();
    }
}
