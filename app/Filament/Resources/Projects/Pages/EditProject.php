<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Filament\Resources\Projects\ProjectResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

class EditProject extends EditRecord
{
    protected static string $resource = ProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->modalDescription('This permanently deletes the project with its proposals, payment requests, payments, documents and timeline.'),
        ];
    }

    /** The form data is sent to the browser, so amounts must not be in it. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return auth()->user()->canSeeMoney() ? $data : Arr::except($data, ['total_value', 'amount_received']);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
