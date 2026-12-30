<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Enums\LeadStage;
use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Models\Lead;
use App\Models\Proposal;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Livewire\Attributes\On;

/**
 * Proposals of the lead's project. A proposal needs a project, so an unconverted lead is converted first.
 *
 * @property Lead $ownerRecord
 */
#[On('profile-updated')]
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
            ->emptyStateDescription(fn () => $this->nextStep())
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

    /** Says what to do next, also when there is no button to press. */
    private function nextStep(): string
    {
        $user = auth()->user();
        $lead = $this->ownerRecord;

        return match (true) {
            $lead->isConverted() && $lead->project?->isVisibleTo($user) && $user->can('create', Proposal::class) => 'The features they asked for are filled in as the scope.',
            $lead->isConverted() => 'You do not have access to create proposals for this project. Ask an admin.',
            $lead->stage === LeadStage::Lost => 'This lead is marked as lost. Add an interaction to reopen it, then convert it to a client to create proposals.',
            ! LeadActions::canConvert($lead) => 'Price offers for this lead are listed here. Ask an admin to convert the lead to a client first.',
            default => 'Price offers for this lead are listed here. Convert the lead to a client first, because a proposal belongs to a project.',
        };
    }
}
