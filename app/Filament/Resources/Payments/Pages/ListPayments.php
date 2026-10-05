<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PaymentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Record payment')];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'month' => Tab::make('This month')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('paid_at', '>=', now()->startOfMonth())),
            'year' => Tab::make('This year')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('paid_at', '>=', now()->startOfYear())),
        ];
    }
}
