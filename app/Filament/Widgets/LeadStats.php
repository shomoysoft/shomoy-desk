<?php

namespace App\Filament\Widgets;

use App\Enums\LeadStage;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
        $stages = [LeadStage::New, LeadStage::Contacted];
        $leads = LeadResource::getEloquentQuery()->select(['id', 'stage'])
            ->withExists(['activities as is_upcoming' => fn (Builder $activity) => $activity->planned()]);

        // One query for all cards.
        $counts = DB::query()->fromSub($leads, 'leads')->selectRaw('count(*) as total, sum(is_upcoming) as upcoming');
        foreach ($stages as $stage) {
            $counts->selectRaw("sum(case when stage = ? then 1 else 0 end) as stage_{$stage->value}", [$stage->value]);
        }
        $counts = $counts->first();

        return [
            Stat::make('Total leads', (int) $counts->total)->url(LeadResource::getUrl('index', ['tab' => 'all'])),
            ...array_map(fn (LeadStage $stage) => Stat::make($stage->getLabel(), (int) $counts->{"stage_{$stage->value}"})
                ->url(LeadResource::getUrl('index', ['tab' => $stage->value])), $stages),
            Stat::make('Upcoming', (int) $counts->upcoming)->url(LeadResource::getUrl('index', ['tab' => 'upcoming'])),
        ];
    }
}
