<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Task;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Activities assigned to the signed-in person: overdue first, then the next seven days. */
class MyActivities extends TableWidget
{
    protected static ?int $sort = -1;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'My activities';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Task::class);
    }

    public function table(Table $table): Table
    {
        return TaskResource::taskTable($table)
            ->query(Task::query()->where('assigned_to', auth()->id())->open()->whereDate('due_at', '<=', today()->addDays(7)))
            ->filters([])
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('Nothing due this week')
            ->emptyStateDescription('Activities assigned to you appear here seven days before they are due.');
    }
}
