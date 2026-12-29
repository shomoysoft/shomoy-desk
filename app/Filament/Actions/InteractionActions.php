<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\InteractionDirection;
use App\Enums\LeadStage;
use App\Filament\Forms\BusinessFields;
use App\Filament\Forms\FilesUpload;
use App\Filament\Forms\LeadFields;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Recording a conversation with a lead or client. */
class InteractionActions
{
    /** Details that are stored as they are typed. */
    private const DETAILS = ['subject', 'direction', 'our_questions', 'decisions'];

    /** Records a call, chat or meeting. On a lead it can also finish tasks, plan the next one and change the status. */
    public static function add(): Action
    {
        return Action::make('addInteraction')
            ->authorize('update')
            ->label('Add interaction')
            ->icon(Heroicon::OutlinedPhone)
            ->color('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Lead|Client $record) => "Interaction with {$record->businessName()}")
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Lead|Client $record) => [
                'type' => ActivityType::Call->value,
                'direction' => InteractionDirection::Outgoing->value,
                'happened_at' => now(),
                'contact_ids' => $record->primaryContact?->is_active ? [$record->primary_contact_id] : [],
                ...($record instanceof Lead ? ['stage' => in_array($record->stage, [LeadStage::New, LeadStage::Lost], true) ? LeadStage::Contacted : $record->stage] : []),
            ])
            ->schema(fn (Lead|Client $record) => [
                Grid::make(2)->schema([
                    ...BusinessFields::interaction($record),
                    ...($record instanceof Lead ? static::leadOutcome($record) : [
                        LeadFields::followUp('follow_up_date')->minDate(today())->columnSpanFull()
                            ->helperText('Adds a follow-up task for you on this date.'),
                    ]),
                    BusinessFields::interactionDetails($record),
                ]),
            ])
            ->action(function (Lead|Client $record, array $data): void {
                $record instanceof Lead ? static::saveForLead($record, $data) : static::saveForClient($record, $data);

                Notification::make()->title('Interaction saved')->success()->send();
            });
    }

    /** @return array<int, Component> */
    private static function leadOutcome(Lead $lead): array
    {
        $openTasks = $lead->tasks()->open()->orderBy('due_at')->get()
            ->mapWithKeys(fn (Task $task) => [$task->id => "{$task->title} (due {$task->due_at->format('d M Y')})"]);

        return [
            LeadFields::followUp('follow_up_date')->label('Next action due')
                ->minDate(today())
                ->helperText('Adds a task for you on this date.')
                ->visible(fn (Get $get) => (bool) LeadActions::stage($get('stage'))?->isOpen()),
            ...LeadActions::statusFields($lead),
            CheckboxList::make('completed_task_ids')->label('Is any of this done now?')
                ->options($openTasks)
                ->visible($openTasks->isNotEmpty())
                ->columnSpanFull(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function saveForLead(Lead $lead, array $data): void
    {
        DB::transaction(function () use ($lead, $data) {
            $lead->completeTasks($data['completed_task_ids'] ?? []);

            if ($data['cancel_tasks'] ?? false) {
                $lead->cancelOpenTasks();
            }

            $lead->logContact(
                type: ActivityType::from($data['type']),
                summary: $data['description'],
                nextFollowUp: filled($data['follow_up_date'] ?? null) ? Carbon::parse($data['follow_up_date']) : null,
                clientNotes: $data['client_notes'] ?? null,
                nextAction: $data['next_action'] ?? null,
                stage: LeadActions::stage($data['stage']),
                lostReason: $data['lost_reason'] ?? null,
                at: Carbon::parse($data['happened_at']),
                details: Arr::only($data, self::DETAILS),
                contactIds: $data['contact_ids'] ?? [],
                files: FilesUpload::files($data),
            );
        });
    }

    /** @param  array<string, mixed>  $data */
    private static function saveForClient(Client $client, array $data): void
    {
        $client->logInteraction(
            Arr::only($data, ['type', 'description', 'client_notes', 'next_action', 'follow_up_date', 'happened_at', ...self::DETAILS]),
            contactIds: $data['contact_ids'] ?? [],
            files: FilesUpload::files($data),
        );
    }
}
