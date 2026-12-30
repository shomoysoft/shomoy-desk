<?php

namespace App\Filament\Widgets;

use App\Filament\Actions\ScheduleActions;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Str;

/** Every scheduled meeting with a lead or client, the earliest first. */
class FollowUps extends TableWidget
{
    protected static ?int $sort = -1;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Upcoming meetings';

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', Lead::class) || auth()->user()?->can('viewAny', Client::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Activity::query()->planned()->ofBusinessesVisibleTo(auth()->user())
                ->with(['lead.participants', 'client', 'project.client'])->orderBy('happened_at')->orderBy('id'))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('No meetings scheduled')
            ->emptyStateDescription('Schedule one on the page of a lead or client.')
            ->columns([
                TextColumn::make('happened_at')->label('When')->dateTime('d M Y, h:i A')
                    ->description(fn (Activity $record) => match (true) {
                        $record->happened_at->isPast() => 'Write the notes',
                        $record->happened_at->isToday() => 'Today',
                        $record->happened_at->isTomorrow() => 'Tomorrow',
                        default => null,
                    }),
                TextColumn::make('business')->label('Lead / client')->weight('bold')
                    ->state(fn (Activity $record) => static::business($record)?->businessName())
                    ->description(fn (Activity $record) => static::business($record)?->phone),
                TextColumn::make('method')->label('How')->badge()->color('info')->placeholder('—')
                    ->state(fn (Activity $record) => $record->type->methodLabel()),
                TextColumn::make('agenda')->label('What for')->placeholder('—')->wrap()->visibleFrom('md')
                    ->state(fn (Activity $record) => Str::limit(implode(': ', array_filter([$record->subject, $record->agenda])), 100) ?: null),
            ])
            ->recordUrl(fn (Activity $record) => static::business($record) instanceof Lead
                ? LeadResource::getUrl('view', ['record' => $record->lead_id])
                : ClientResource::getUrl('view', ['record' => $record->client_id]))
            ->recordActions([
                ScheduleActions::complete()->iconButton()->tooltip('Write notes'),
                ScheduleActions::reschedule()->iconButton()->tooltip('Reschedule'),
                ScheduleActions::cancel()->iconButton()->tooltip('Cancel'),
                ScheduleActions::delete()->iconButton()->tooltip('Delete'),
            ]);
    }

    /** The one this user can open. What was planned on a lead that became a client belongs to both. */
    private static function business(Activity $schedule): Lead|Client|null
    {
        return collect([$schedule->lead, $schedule->client])->filter()
            ->first(fn (Lead|Client $business) => auth()->user()->can('view', $business));
    }
}
