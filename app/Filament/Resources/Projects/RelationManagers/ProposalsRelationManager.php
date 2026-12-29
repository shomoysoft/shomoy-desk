<?php

namespace App\Filament\Resources\Projects\RelationManagers;

use App\Filament\Resources\Proposals\ProposalResource;
use App\Models\Project;
use App\Models\Proposal;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/** @property Project $ownerRecord */
class ProposalsRelationManager extends RelationManager
{
    protected static string $relationship = 'proposals';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return ProposalResource::table($table)
            ->headerActions([
                Action::make('create')
                    ->authorize(fn () => auth()->user()->can('create', Proposal::class))
                    ->label('New proposal')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn () => ProposalResource::getUrl('create', ['project_id' => $this->ownerRecord->getKey()])),
            ])
            ->filters([]);
    }
}
