<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\PaymentRequest;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|array|null $columns = 4;

    public static function canView(): bool
    {
        return (bool) auth()->user()?->canSeeMoney();
    }

    protected function getStats(): array
    {
        $projects = ProjectResource::getEloquentQuery()->selectTotals()->first();
        $totalValue = (float) $projects->value_sum;
        $outstanding = (float) $projects->outstanding_sum;

        $payments = PaymentResource::getEloquentQuery()->toBase()
            ->selectRaw('sum(amount) as total, sum(case when paid_at >= ? then amount else 0 end) as this_month', [now()->startOfMonth()->toDateString()])
            ->first();
        $received = (float) $payments->total;
        $thisMonth = (float) $payments->this_month;

        $overdue = PaymentRequestResource::getEloquentQuery()->overdue()->with('payments')->get();
        $overdueAmount = $overdue->sum(fn (PaymentRequest $request) => $request->balance());

        return [
            Stat::make('Projects', $projects->projects_count)
                ->description((int) $projects->active_count.' active · '.(int) $projects->completed_count.' completed')
                ->descriptionIcon(Heroicon::OutlinedBriefcase)
                ->url(ProjectResource::canAccess() ? ProjectResource::getUrl('index', ['tab' => 'active']) : null),
            Stat::make('Total project value', taka($totalValue))
                ->description('Received this month: '.taka($thisMonth))
                ->descriptionIcon(Heroicon::OutlinedArrowTrendingUp)
                ->color('primary'),
            Stat::make('Received', taka($received))
                ->description($totalValue > 0 ? round($received / $totalValue * 100).'% collected' : 'No projects yet')
                ->descriptionIcon(Heroicon::OutlinedBanknotes)
                ->color('success'),
            Stat::make('Outstanding', taka($outstanding))
                ->description($overdue->isNotEmpty()
                    ? taka($overdueAmount).' overdue on '.$overdue->count().' request(s)'
                    : 'Nothing overdue')
                ->descriptionIcon($overdue->isNotEmpty() ? Heroicon::OutlinedExclamationTriangle : Heroicon::OutlinedCheckCircle)
                ->color($overdue->isNotEmpty() ? 'danger' : 'warning')
                ->url(PaymentRequestResource::canAccess()
                    ? PaymentRequestResource::getUrl('index', ['tab' => $overdue->isNotEmpty() ? 'overdue' : 'open'])
                    : null),
        ];
    }
}
