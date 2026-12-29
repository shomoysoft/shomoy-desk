<?php

namespace App\Filament\Widgets;

use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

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
            ->query(LeadResource::getEloquentQuery()->open()->with('participants')->withNextTask()
                ->whereHas('tasks', fn (Builder $task) => $task->open()->where('due_at', '<=', today()->addDays(7)->endOfDay()))
                ->orderBy('next_task_at')->orderBy('id'))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No follow-ups this week')
            ->emptyStateDescription('Leads appear here seven days before their next task is due.')
            ->columns([
                TextColumn::make('name')->label('Lead')->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->placeholder('—')->url(fn (Lead $record) => $record->phone ? "tel:{$record->phone}" : null),
                TextColumn::make('interest')->label('Service')->placeholder('—')->visibleFrom('md'),
                TextColumn::make('stage')->label('Status')->badge(),
                TextColumn::make('next_task_at')->label('Next task')->date('d M')
                    ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                    ->description(fn (Lead $record) => match (true) {
                        $record->isFollowUpOverdue() => 'Overdue: ',
                        $record->next_task_at->isToday() => 'Today: ',
                        default => '',
                    }.Str::limit($record->nextTask->title, 40)),
            ])
            ->recordUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                InteractionActions::add()->iconButton()->tooltip('Add interaction'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
                LeadActions::messengerChat()->iconButton()->tooltip('Open Messenger chat'),
            ]);
    }
}
