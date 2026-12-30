<?php

namespace App\Filament\Widgets;

use App\Enums\LeadCategory;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** How many leads are in each category now. Every card opens the matching list. */
class LeadStats extends StatsOverviewWidget
{
    protected static ?int $sort = 0;

    protected ?string $heading = 'Leads';

    protected int|array|null $columns = ['default' => 2, 'md' => 4];

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Lead::class);
    }

    protected function getStats(): array
    {
        return [
            Stat::make('Total leads', LeadResource::getEloquentQuery()->count())->url(LeadResource::getUrl('index', ['tab' => 'all'])),
            ...array_map(fn (LeadCategory $category) => Stat::make($category->getLabel(), LeadResource::getEloquentQuery()->inCategory($category)->count())
                ->url(LeadResource::getUrl('index', ['tab' => $category->value])), LeadCategory::cases()),
        ];
    }
}
