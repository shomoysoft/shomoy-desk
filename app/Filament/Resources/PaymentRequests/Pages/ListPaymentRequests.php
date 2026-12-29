<?php

namespace App\Filament\Resources\PaymentRequests\Pages;

use App\Enums\PaymentRequestStatus;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPaymentRequests extends ListRecords
{
    protected static string $resource = PaymentRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New payment request')];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('Open')
                ->badge(PaymentRequestResource::getEloquentQuery()->open()->count())
                ->modifyQueryUsing(fn (Builder $query) => $query->open()),
            'overdue' => Tab::make('Overdue')
                ->badge(PaymentRequestResource::getEloquentQuery()->overdue()->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->overdue()),
            'paid' => Tab::make('Paid')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', PaymentRequestStatus::Paid)),
            'all' => Tab::make('All'),
        ];
    }
}
