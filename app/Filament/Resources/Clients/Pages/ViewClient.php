<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\ScheduleActions;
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

    /** Status and next meeting stay visible on every tab. */
    public function getSubheading(): string
    {
        $next = $this->getRecord()->nextSchedule?->happened_at;

        return $this->getRecord()->status->getLabel().' client'.($next ? ' · Next meeting '.$next->format('d M Y, h:i A') : '');
    }

    protected function getHeaderActions(): array
    {
        return [
            InteractionActions::add(),
            InteractionActions::noAnswer(),
            ScheduleActions::plan(),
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
