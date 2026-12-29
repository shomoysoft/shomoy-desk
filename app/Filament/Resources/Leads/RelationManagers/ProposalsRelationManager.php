<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Models\Lead;
use App\Models\Proposal;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Proposals of the lead's project. A proposal needs a project, so an unconverted lead is converted first.
 *
 * @property Lead $ownerRecord
 */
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
            ->emptyStateHeading('No proposals yet')
            ->emptyStateDescription(fn () => $this->ownerRecord->isConverted()
                ? 'The features they asked for are filled in as the scope.'
                : 'Convert the lead to a client first. Then you can create proposals and payment requests for the project.')
            ->headerActions([
                LeadActions::convert()->record(fn () => $this->ownerRecord),
                Action::make('create')
                    ->authorize(fn () => auth()->user()->can('create', Proposal::class))
                    ->label('New proposal')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(fn () => (bool) $this->ownerRecord->project?->isVisibleTo(auth()->user()))
                    ->url(fn () => ProposalResource::getUrl('create', ['project_id' => $this->ownerRecord->project_id])),
            ])
            ->filters([]);
    }
}
