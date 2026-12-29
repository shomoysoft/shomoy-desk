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
                ->successRedirectUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record])),
        ];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('Open')
                ->modifyQueryUsing(fn (Builder $query) => $query->open()),
            'today' => Tab::make('Today and overdue')
                ->badge(Lead::query()->dueForFollowUp()->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->dueForFollowUp()),
            'upcoming' => Tab::make('Upcoming')
                ->modifyQueryUsing(fn (Builder $query) => $query->upcomingFollowUp()),
            'unplanned' => Tab::make('No follow-up date')
                ->badge(Lead::query()->open()->whereNull('next_follow_up_date')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->open()->whereNull('next_follow_up_date')),
            'papers' => Tab::make('Waiting for papers')
                ->modifyQueryUsing(fn (Builder $query) => $query->open()->whereHas('documentRequests', fn (Builder $q) => $q->pending())),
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
