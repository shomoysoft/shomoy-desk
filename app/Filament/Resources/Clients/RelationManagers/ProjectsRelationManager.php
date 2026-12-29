<?php

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Client;
use App\Models\Project;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** @property Client $ownerRecord */
class ProjectsRelationManager extends RelationManager
{
    protected static string $relationship = 'projects';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('code')->weight('bold'),
                TextColumn::make('name')->wrap()->description(fn (Project $record) => $record->type),
                TextColumn::make('status')->badge(),
                TextColumn::make('total_value')->label('Value')->numeric(0)->prefix('৳')
                    ->visible(fn () => auth()->user()->canSeeMoney()),
                TextColumn::make('amount_received')->label('Received')->numeric(0)->prefix('৳')->color('success')
                    ->visible(fn () => auth()->user()->canSeeMoney()),
                TextColumn::make('outstanding')->visible(fn () => auth()->user()->canSeeMoney())
                    ->state(fn (Project $record) => $record->outstanding())
                    ->numeric(0)->prefix('৳')->color(fn ($state) => $state > 0 ? 'danger' : 'gray'),
            ])
            ->headerActions([
                Action::make('create')
                    ->authorize(fn () => auth()->user()->can('create', Project::class))
                    ->label('New project')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn () => ProjectResource::getUrl('create', ['client_id' => $this->ownerRecord->getKey()])),
            ])
            ->recordUrl(fn (Project $record) => ProjectResource::getUrl('view', ['record' => $record]));
    }
}
