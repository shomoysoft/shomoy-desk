<?php

namespace App\Filament\Widgets;

use App\Filament\Actions\RecordPaymentAction;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\PaymentRequest;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Open payment requests, oldest due date first. */
class PaymentsDue extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 1;

    protected static ?string $heading = 'Payments due';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('viewAny', PaymentRequest::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(PaymentRequestResource::getEloquentQuery()->open()->with(['project.client', 'payments'])->orderByRaw('due_date IS NULL')->orderBy('due_date'))
            ->paginated([5, 10])
            ->paginationMode(PaginationMode::Default)
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No payments due')
            ->emptyStateDescription('Every payment request has been paid.')
            ->columns([
                TextColumn::make('project.client.company_name')->label('Client')->weight('bold')
                    ->description(fn (PaymentRequest $record) => "{$record->number} · {$record->stage}"),
                TextColumn::make('balance')->label('Due')
                    ->state(fn (PaymentRequest $record) => $record->balance())
                    ->numeric(0)->prefix('৳'),
                TextColumn::make('due_date')->date('d M')->placeholder('—')
                    ->color(fn (PaymentRequest $record) => $record->isOverdue() ? 'danger' : null)
                    ->description(fn (PaymentRequest $record) => $record->isOverdue() ? 'Overdue' : null),
            ])
            ->recordUrl(fn (PaymentRequest $record) => ProjectResource::canAccess() ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
            ->recordActions([
                RecordPaymentAction::forPaymentRequest()->iconButton(),
            ]);
    }
}
