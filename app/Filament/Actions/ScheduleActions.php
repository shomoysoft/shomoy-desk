<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\ScheduleStatus;
use App\Filament\Forms\BusinessFields;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/** Planning the next contact with a lead or client, and closing it afterwards. */
class ScheduleActions
{
    public static function plan(): Action
    {
        return Action::make('planSchedule')
            ->authorize('update')
            ->label('Set next contact')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalHeading(fn (Lead|Client $record) => "Next contact with {$record->businessName()}")
            ->modalSubmitActionLabel('Save')
            ->schema([Grid::make(2)->schema(BusinessFields::schedule())])
            ->action(function (Lead|Client $record, array $data): void {
                $record->planSchedule(...BusinessFields::plannedValues($data));

                Notification::make()->title('Next contact planned')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    public static function complete(): Action
    {
        return static::close('completeSchedule', ScheduleStatus::Completed)
            ->label('Done')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->modalHeading(fn (Activity $record) => "{$record->title()} done?")
            ->modalDescription('If you talked, write it down as well with "Start call" or "Add call or meeting".')
            ->modalSubmitActionLabel('Mark as done');
    }

    public static function cancel(): Action
    {
        return static::close('cancelSchedule', ScheduleStatus::Cancelled)
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalHeading('Cancel this planned contact?')
            ->modalDescription('It stays in the history as cancelled. To move it to another day, use "Reschedule" instead.')
            ->modalSubmitActionLabel('Yes, cancel it')
            ->modalCancelActionLabel('Keep it');
    }

    public static function reschedule(): Action
    {
        return Action::make('reschedule')
            ->authorize('update')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->visible(fn (Activity $record) => $record->isPending())
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Activity $record) => [
                'date' => $record->happened_at->toDateString(),
                'time' => $record->happened_at->format('H:i'),
                // A plan that was a task before has no method yet.
                'method' => array_key_exists($record->type->value, ActivityType::methods()) ? $record->type->value : null,
                'agenda' => $record->agenda,
            ])
            ->schema([Grid::make(2)->schema(BusinessFields::schedule())])
            ->action(function (Activity $record, array $data): void {
                $record->reschedule(...BusinessFields::plannedValues($data));

                Notification::make()->title('Saved')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    private static function close(string $name, ScheduleStatus $status): Action
    {
        return Action::make($name)
            ->authorize('update')
            ->visible(fn (Activity $record) => $record->isPending())
            ->requiresConfirmation()
            ->action(function (Activity $record) use ($status): void {
                $record->closeSchedule($status);

                Notification::make()->title("{$record->title()}: {$record->schedule_status?->getLabel()}")->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }
}
