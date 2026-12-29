<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->disabled(fn () => $this->mustBeKept())
                ->tooltip(fn () => $this->mustBeKept() ? 'Clients with projects or any history cannot be deleted. Set the status to Inactive instead.' : null),
        ];
    }

    private function mustBeKept(): bool
    {
        return $this->getRecord()->projects()->exists() || $this->getRecord()->hasHistory();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
