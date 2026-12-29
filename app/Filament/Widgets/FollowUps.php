<?php

namespace App\Filament\Widgets;

use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Leads to contact: overdue first, then today and the next seven days. */
class FollowUps extends TableWidget
{
    protected static ?int $sort = -1;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Lead follow-ups';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Lead::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(LeadResource::getEloquentQuery()->open()->whereDate('next_follow_up_date', '<=', today()->addDays(7))->orderBy('next_follow_up_date')->orderBy('id'))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No follow-ups this week')
            ->emptyStateDescription('Leads appear here seven days before their follow-up date.')
            ->columns([
                TextColumn::make('name')->label('Lead')->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->url(fn (Lead $record) => "tel:{$record->phone}"),
                TextColumn::make('interest')->label('Service')->placeholder('—')->visibleFrom('md'),
                TextColumn::make('stage')->label('Status')->badge(),
                TextColumn::make('next_follow_up_date')->label('Follow-up')->date('d M')
                    ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                    ->description(fn (Lead $record) => match (true) {
                        $record->isFollowUpOverdue() => 'Overdue',
                        $record->next_follow_up_date->isToday() => 'Today',
                        default => null,
                    }),
            ])
            ->recordUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                InteractionActions::add()->iconButton()->tooltip('Add interaction'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
            ]);
    }
}
