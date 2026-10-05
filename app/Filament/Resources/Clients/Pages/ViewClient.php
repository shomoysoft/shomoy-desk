<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newProject')
                ->label('New project')
                ->icon(Heroicon::OutlinedPlus)
                ->url(fn () => ProjectResource::getUrl('create', ['client_id' => $this->getRecord()->getKey()])),
            EditAction::make(),
        ];
    }
}
