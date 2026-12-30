<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\TaskStatus;
use App\Filament\Forms\BusinessFields;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/** Reporting progress on a follow-up task. */
class TaskActions
{
    public static function complete(): Action
    {
        return Action::make('complete')
            ->authorize('progress')
            ->label('Mark as done')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Task $record) => $record->status->isOpen())
            ->modalHeading(fn (Task $record) => $record->title)
            ->modalSubmitActionLabel('Mark as done')
            ->schema([
                Textarea::make('completion_notes')->placeholder('What was the result?')->rows(3)->maxLength(10000)
                    ->required(fn (Get $get) => (bool) $get('save_interaction')),
                Toggle::make('save_interaction')->live()
                    ->label(fn (Task $record) => static::meeting($record) ? 'Save as the result of the meeting' : 'Also save as interaction')
                    ->default(fn (Task $record) => (bool) static::meeting($record))
                    ->helperText('Turn on if you talked to them. The notes are added to the interactions.')
                    ->visible(fn (Task $record) => (bool) static::editableBusiness($record)),
                Select::make('interaction_type')->label('Communication type')
                    ->options(Arr::except(ActivityType::manual(), ActivityType::Note->value))
                    ->default(fn (Task $record) => static::meeting($record)?->type->value ?? ActivityType::Call->value)->required()->native(false)
                    ->visible(fn (Get $get) => (bool) $get('save_interaction')),
            ])
            ->action(function (Task $record, array $data): void {
                DB::transaction(function () use ($record, $data) {
                    $business = static::editableBusiness($record);
                    $record->update(['completion_notes' => $data['completion_notes'] ?? null, 'status' => TaskStatus::Completed]);

                    if ($business && ($data['save_interaction'] ?? false)) {
                        static::saveInteraction($record, $business, ActivityType::from($data['interaction_type']), $data['completion_notes']);
                    }
                });
            })
            ->successNotificationTitle('Task completed')
            ->after(function (Action $action, Component $livewire): void {
                $livewire->dispatch('profile-updated');
                $action->success();
            });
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
            ->after(function (Action $action, Component $livewire): void {
                $livewire->dispatch('profile-updated');
                $action->success();
            });
    }

    /** Where this user may record a conversation. What is added to a converted lead also shows on its client. */
    private static function editableBusiness(Task $task): Client|Lead|null
    {
        return collect([$task->lead, $task->client])->filter()
            ->first(fn (Client|Lead $business) => auth()->user()->can('update', $business));
    }

    /** The planned meeting this task reminds of. */
    private static function meeting(Task $task): ?Activity
    {
        return $task->interaction?->is_planned ? $task->interaction : null;
    }

    /** A lost lead is not reopened. */
    private static function saveInteraction(Task $task, Client|Lead $business, ActivityType $type, string $notes): void
    {
        $meeting = static::meeting($task);
        $contactIds = $meeting?->contacts->modelKeys() ?? array_filter([$task->contact_id]);
        $details = ['subject' => $meeting?->subject ?? $task->title];

        if ($business instanceof Client) {
            $business->logInteraction(
                [...$details, 'type' => $type, 'description' => $notes, 'happened_at' => $meeting?->heldAt() ?? now()],
                $contactIds,
                meeting: $meeting,
            );

            return;
        }

        $business->logContact(
            type: $type,
            summary: $notes,
            stage: $business->stage === LeadStage::Lost ? LeadStage::Lost : $business->stage->afterTalking(),
            lostReason: $business->lost_reason,
            at: $meeting?->heldAt(),
            details: $details,
            contactIds: $contactIds,
            meeting: $meeting,
        );
    }
}
