<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use Filament\Widgets\ChartWidget;

/** Money received per month over the last 12 months. */
class RevenueChart extends ChartWidget
{
    protected static ?int $sort = 2;

    protected ?string $heading = 'Payments received — last 12 months';

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->canSeeMoney();
    }

    protected function getData(): array
    {
        $start = now()->startOfMonth()->subMonths(11);

        $totals = PaymentResource::getEloquentQuery()->whereDate('paid_at', '>=', $start)
            ->get(['amount', 'paid_at'])
            ->groupBy(fn (Payment $payment) => $payment->paid_at->format('Y-m'))
            ->map(fn ($payments) => (float) $payments->sum('amount'));

        $months = collect(range(0, 11))->map(fn (int $i) => $start->copy()->addMonths($i));

        return [
            'datasets' => [[
                'label' => 'Received (৳)',
                'data' => $months->map(fn ($month) => $totals[$month->format('Y-m')] ?? 0)->all(),
                'backgroundColor' => 'rgba(99, 102, 241, 0.75)',
                'borderRadius' => 4,
            ]],
            'labels' => $months->map(fn ($month) => $month->format('M y'))->all(),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true]],
        ];
    }
}
