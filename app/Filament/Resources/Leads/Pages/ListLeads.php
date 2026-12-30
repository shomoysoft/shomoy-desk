<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\LeadCategory;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;

class ListLeads extends ListRecords
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add lead')
                ->modalHeading('New lead')
                ->modalWidth(Width::ThreeExtraLarge)
                ->schema(LeadFields::form())
                ->successRedirectUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record])),
        ];
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make('All')];

        foreach (LeadCategory::cases() as $category) {
            $tabs[$category->value] = Tab::make($category->getLabel())
                ->badge(LeadResource::getEloquentQuery()->inCategory($category)->count() ?: null)
                ->badgeColor($category->getColor())
                ->modifyQueryUsing(fn (Builder $query) => $query->inCategory($category));
        }

        // Employees cannot see these, so an admin has to give them to someone.
        if (auth()->user()->isAdmin()) {
            $tabs['unassigned'] = Tab::make('Not assigned')
                ->badge(Lead::query()->whereNull('assigned_to')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('assigned_to'));
        }

        return $tabs;
    }
}
