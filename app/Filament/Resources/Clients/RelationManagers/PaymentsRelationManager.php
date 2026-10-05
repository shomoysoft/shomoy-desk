<?php

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Filament\Actions\PdfActions;
use App\Models\Payment;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Payment history across all of the client's projects (read-only). */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Payment history';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('receipt_number')
            ->defaultSort('paid_at', 'desc')
            ->columns([
                TextColumn::make('paid_at')->label('Date')->date('d M Y')->sortable(),
                TextColumn::make('receipt_number')->label('Receipt')->weight('bold'),
                TextColumn::make('project.name')->label('Project')->wrap(),
                TextColumn::make('method')->badge()->color('gray'),
                TextColumn::make('reference')->placeholder('—')->toggleable(),
                TextColumn::make('amount')->numeric(0)->prefix('৳')
                    ->summarize(Sum::make()->label('Total')->numeric(0)->prefix('৳')),
            ])
            ->recordActions([
                PdfActions::receipt(),
            ]);
    }
}
