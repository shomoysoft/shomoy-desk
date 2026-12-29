<?php

namespace App\Filament\Actions;

use App\Enums\TaskStatus;
use App\Filament\Forms\BusinessFields;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;

/** Reporting progress on a follow-up activity. */
class TaskActions
{
    public static function complete(): Action
    {
        return Action::make('complete')
            ->authorize('progress')
            ->label('Complete')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Task $record) => $record->status->isOpen())
            ->modalHeading(fn (Task $record) => $record->title)
            ->modalSubmitActionLabel('Mark as completed')
            ->schema([
                Textarea::make('completion_notes')->placeholder('What was the result?')->rows(3)->maxLength(10000),
            ])
            ->action(fn (Task $record, array $data) => $record->update([...$data, 'status' => TaskStatus::Completed]))
            ->successNotificationTitle('Activity completed')
            ->after(fn (Action $action) => $action->success());
    }

    public static function changeStatus(): Action
    {
        return Action::make('changeStatus')
            ->authorize('progress')
            ->label('Change status')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->fillForm(fn (Task $record) => $record->only(['status', 'completion_notes']))
            ->schema([
                Select::make('status')->options(TaskStatus::class)->required()->native(false)->live(),
                BusinessFields::completionNotes(),
            ])
            ->action(fn (Task $record, array $data) => $record->update($data))
            ->successNotificationTitle('Status changed')
            ->after(fn (Action $action) => $action->success());
    }
}
