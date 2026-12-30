<?php

namespace App\Filament\Widgets;

use App\Enums\LeadStage;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** How many leads wait for a first call, were contacted or have a scheduled meeting. Every card opens the matching list. */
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
            ...array_map(fn (LeadStage $stage) => Stat::make($stage->getLabel(), LeadResource::getEloquentQuery()->where('stage', $stage)->count())
                ->url(LeadResource::getUrl('index', ['tab' => $stage->value])), [LeadStage::New, LeadStage::Contacted]),
            Stat::make('Upcoming', LeadResource::getEloquentQuery()->upcoming()->count())->url(LeadResource::getUrl('index', ['tab' => 'upcoming'])),
        ];
    }
}
