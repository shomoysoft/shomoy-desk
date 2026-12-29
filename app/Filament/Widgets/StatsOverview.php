<?php

namespace App\Filament\Widgets;

use App\Enums\ProjectStatus;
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
        $billable = ProjectResource::getEloquentQuery()->where('status', '!=', ProjectStatus::Cancelled);

        $totalValue = (float) (clone $billable)->sum('total_value');
        $received = (float) PaymentResource::getEloquentQuery()->sum('amount');
        $outstanding = (float) (clone $billable)
            ->selectRaw('COALESCE(SUM(CASE WHEN total_value > amount_received THEN total_value - amount_received ELSE 0 END), 0) as due')
            ->value('due');

        $overdue = PaymentRequestResource::getEloquentQuery()->overdue()->with('payments')->get();
        $overdueAmount = $overdue->sum(fn (PaymentRequest $request) => $request->balance());

        $thisMonth = (float) PaymentResource::getEloquentQuery()->whereDate('paid_at', '>=', now()->startOfMonth())->sum('amount');

        return [
            Stat::make('Projects', ProjectResource::getEloquentQuery()->count())
                ->description(ProjectResource::getEloquentQuery()->whereIn('status', ProjectStatus::active())->count().' active · '
                    .ProjectResource::getEloquentQuery()->where('status', ProjectStatus::Completed)->count().' completed')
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
