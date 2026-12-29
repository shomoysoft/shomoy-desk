<?php

namespace App\Filament\Resources\Projects\Pages;

use App\Enums\ProjectStatus;
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ListProjects extends ListRecords
{
    protected static string $resource = ProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New project')];
    }

    public function getTabs(): array
    {
        $pipeline = [ProjectStatus::Lead, ProjectStatus::ProposalSent];

        $tabs = [
            'all' => Tab::make('All'),
            'active' => Tab::make('Active')
                ->badge(ProjectResource::getEloquentQuery()->whereIn('status', ProjectStatus::active())->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ProjectStatus::active())),
            'pipeline' => Tab::make('Leads & proposals')
                ->badge(ProjectResource::getEloquentQuery()->whereIn('status', $pipeline)->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', $pipeline)),
            'unpaid' => Tab::make('With outstanding')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereColumn('amount_received', '<', 'total_value')
                    ->where('status', '!=', ProjectStatus::Cancelled)),
            'completed' => Tab::make('Completed')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', ProjectStatus::Completed)),
            'cancelled' => Tab::make('Cancelled')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', ProjectStatus::Cancelled)),
        ];

        return auth()->user()->canSeeMoney() ? $tabs : Arr::except($tabs, 'unpaid');
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }
}
