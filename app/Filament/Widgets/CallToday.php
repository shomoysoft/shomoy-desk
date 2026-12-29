<?php

namespace App\Filament\Widgets;

use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Leads whose follow-up is today or was missed, oldest first. */
class CallToday extends TableWidget
{
    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Call today';

    public function table(Table $table): Table
    {
        return $table
            ->query(Lead::query()->dueForFollowUp()->orderBy('next_follow_up_date')->orderBy('id'))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No calls due today')
            ->emptyStateDescription('Leads appear here on their follow-up date.')
            ->columns([
                TextColumn::make('name')->label('Lead')->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->url(fn (Lead $record) => "tel:{$record->phone}"),
                TextColumn::make('interest')->placeholder('—'),
                TextColumn::make('stage')->badge(),
                TextColumn::make('next_follow_up_date')->label('Follow-up')->date('d M')
                    ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                    ->description(fn (Lead $record) => $record->isFollowUpOverdue() ? 'Overdue' : null),
            ])
            ->recordUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                LeadActions::logCall()->iconButton()->tooltip('Log call'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
            ]);
    }
}
