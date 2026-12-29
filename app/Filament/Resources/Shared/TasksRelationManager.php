<?php

namespace App\Filament\Resources\Shared;

use App\Filament\Forms\BusinessFields;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Client;
use App\Models\Lead;
use Filament\Actions\CreateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Livewire\Attributes\On;

/**
 * What needs to happen for a lead or client, and what was done.
 *
 * @property Lead|Client $ownerRecord
 */
#[On('profile-updated')]
class TasksRelationManager extends RelationManager
{
    protected static string $relationship = 'tasks';

    protected static ?string $title = 'Activities';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function getTabs(): array
    {
        return TaskResource::tabs($this->ownerRecord->tasks()->getQuery());
    }

    public function table(Table $table): Table
    {
        return TaskResource::taskTable($table, showBusiness: false)
            ->modelLabel('activity')
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn () => auth()->user()->can('update', $this->ownerRecord))
                    ->label('Add activity')
                    ->icon(Heroicon::OutlinedPlus)
                    ->schema(fn () => [Grid::make(2)->schema(BusinessFields::task($this->ownerRecord))])
                    ->after(fn () => $this->dispatch('profile-updated')),
            ]);
    }
}
