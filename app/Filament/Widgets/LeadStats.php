<?php

namespace App\Filament\Widgets;

use App\Enums\LeadStage;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** How many leads are in each status now. Every card opens the matching list. */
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
        $counts = LeadResource::getEloquentQuery()->toBase()->selectRaw('stage, COUNT(*) as total')->groupBy('stage')->pluck('total', 'stage');
        $due = LeadResource::getEloquentQuery()->dueForFollowUp()->count();

        $status = fn (string $label, LeadStage $stage) => Stat::make($label, $counts[$stage->value] ?? 0)
            ->url(LeadResource::getUrl('index', ['tab' => 'all', 'filters' => ['stage' => ['values' => [$stage->value]]]]));

        return [
            Stat::make('Total leads', $counts->sum())->url(LeadResource::getUrl('index', ['tab' => 'all'])),
            $status('New leads', LeadStage::New),
            $status('Interested', LeadStage::Interested),
            $status('Meetings scheduled', LeadStage::MeetingScheduled),
            $status('Proposals sent', LeadStage::ProposalSent),
            $status('Won clients', LeadStage::Won),
            $status('Lost leads', LeadStage::Lost),
            Stat::make('Upcoming follow-ups', LeadResource::getEloquentQuery()->upcomingFollowUp()->count())
                ->description($due ? "{$due} due today or overdue" : 'Nothing due today')
                ->color($due ? 'danger' : 'gray')
                ->url(LeadResource::getUrl('index', ['tab' => $due ? 'today' : 'upcoming'])),
        ];
    }
}
