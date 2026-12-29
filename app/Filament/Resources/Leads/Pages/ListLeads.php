<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\LeadStage;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ListLeads extends ListRecords
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Quick add')
                ->modalHeading('New lead')
                ->schema(LeadFields::quick())
                ->after(function (Lead $record, array $data): void {
                    if (filled($data['follow_up_date'] ?? null)) {
                        $record->planFollowUp(Carbon::parse($data['follow_up_date']), assignee: $record->assignee ?? auth()->user());
                    }
                })
                ->successRedirectUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record])),
        ];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('Open')
                ->modifyQueryUsing(fn (Builder $query) => $query->open()),
            'today' => Tab::make('Today and overdue')
                ->badge(LeadResource::getEloquentQuery()->dueForFollowUp()->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->dueForFollowUp()),
            'upcoming' => Tab::make('Upcoming')
                ->modifyQueryUsing(fn (Builder $query) => $query->upcomingFollowUp()),
            'unplanned' => Tab::make('No next task')
                ->badge(LeadResource::getEloquentQuery()->withoutNextTask()->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->withoutNextTask()),
            'papers' => Tab::make('Waiting for papers')
                ->modifyQueryUsing(fn (Builder $query) => $query->open()->whereHas('documentRequests', fn (Builder $q) => $q->pending())),
            // Employees cannot see these, so an admin has to give them to someone.
            ...(auth()->user()->isAdmin() ? ['unassigned' => Tab::make('Not assigned')
                ->badge(Lead::query()->open()->whereNull('assigned_to')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->open()->whereNull('assigned_to'))] : []),
            'won' => Tab::make('Won')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('stage', LeadStage::Won)),
            'lost' => Tab::make('Lost')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('stage', LeadStage::Lost)),
            'all' => Tab::make('All'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'open';
    }
}
