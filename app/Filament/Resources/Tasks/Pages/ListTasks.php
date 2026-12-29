<?php

namespace App\Filament\Resources\Tasks\Pages;

use App\Filament\Resources\Tasks\TaskResource;
use Filament\Resources\Pages\ListRecords;

class ListTasks extends ListRecords
{
    protected static string $resource = TaskResource::class;

    protected ?string $subheading = 'What needs to happen next for your leads and clients.';

    public function getTabs(): array
    {
        return TaskResource::tabs(TaskResource::getEloquentQuery());
    }
}
