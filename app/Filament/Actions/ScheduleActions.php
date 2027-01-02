<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\ScheduleStatus;
use App\Filament\Forms\BusinessFields;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/** Scheduling a meeting with a lead or client, and writing down what was said once it took place. */
class ScheduleActions
{
    public static function plan(): Action
    {
        return Action::make('planSchedule')
            ->authorize('update')
            ->label('Schedule meeting')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalHeading(fn (Lead|Client $record) => "Schedule a meeting with {$record->businessName()}")
            ->modalDescription('A phone call counts as a meeting too. The assigned person gets a reminder in the bell 30 minutes before. It is listed on the dashboard until you write the notes, move it or cancel it.')
            ->modalSubmitActionLabel('Schedule')
            ->schema(fn (Lead|Client $record) => [Grid::make(2)->schema(BusinessFields::schedule($record))])
            ->action(function (Lead|Client $record, array $data): void {
                $record->planSchedule(...BusinessFields::plannedValues($data));

                Notification::make()->title('Meeting scheduled')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    public static function complete(): Action
    {
        return Action::make('completeSchedule')
            ->authorize('update')
            ->label('Write notes')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Activity $record) => $record->isPending())
            ->modalHeading('How did the meeting go?')
            ->modalDescription(fn (Activity $record) => ($record->agenda ? "Planned: {$record->agenda}. " : '').'If nobody answered, use "No answer" on the page of the lead or client instead.')
            ->modalSubmitActionLabel('Save notes')
            ->fillForm(fn (Activity $record) => ['type' => array_key_exists($record->type->value, ActivityType::interactions()) ? $record->type->value : null])
            ->schema([
                Select::make('type')->label('How')->options(ActivityType::interactions())->required(),
                Textarea::make('description')->label('Notes')->placeholder('What they said, what they need and what was agreed')
                    ->rows(8)->required()->maxLength(10000),
            ])
            ->action(function (Activity $record, array $data): void {
                $record->completeWithNotes(ActivityType::from($data['type']), $data['description']);

                Notification::make()->title('Meeting notes saved')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    public static function cancel(): Action
    {
        return Action::make('cancelSchedule')
            ->authorize('update')
            ->visible(fn (Activity $record) => $record->isPending())
            ->requiresConfirmation()
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalHeading('Cancel this meeting?')
            ->modalDescription('It stays in the list as cancelled. To move it to another day, use "Reschedule" instead.')
            ->modalSubmitActionLabel('Yes, cancel it')
            ->modalCancelActionLabel('Keep it')
            ->action(function (Activity $record): void {
                $record->closeSchedule(ScheduleStatus::Cancelled);

                Notification::make()->title("{$record->title()}: {$record->schedule_status?->getLabel()}")->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    /** Also for a meeting that took place, together with its notes. */
    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->authorize('delete')
            ->modalHeading(fn (Activity $record) => $record->is_planned ? 'Delete this meeting?' : 'Delete this entry and its notes?')
            ->modalDescription(fn (Activity $record) => $record->is_planned
                ? 'It is removed completely. If it was called off, "Cancel" keeps it in the list instead.'
                : 'It is removed completely. Attachments stay under the documents.')
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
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
                'contact_ids' => $record->contacts->modelKeys(),
            ])
            ->schema(fn (Activity $record) => [Grid::make(2)->schema(BusinessFields::schedule($record))])
            ->action(function (Activity $record, array $data): void {
                $record->reschedule(...BusinessFields::plannedValues($data));

                Notification::make()->title('Saved')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }
}
