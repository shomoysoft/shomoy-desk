<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\InteractionDirection;
use App\Enums\LeadStage;
use App\Filament\Forms\BusinessFields;
use App\Filament\Forms\FilesUpload;
use App\Filament\Forms\LeadFields;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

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
                'contact_ids' => static::primaryContactIds($record),
                ...static::stageAfterTalking($record),
            ])
            ->schema(fn (Lead|Client $record) => static::form($record))
            ->action(function (Lead|Client $record, array $data): void {
                $record instanceof Lead ? static::saveForLead($record, $data) : static::saveForClient($record, $data);

                Notification::make()->title('Interaction saved')->success()->send();
            });
    }

    /** Puts a meeting on the timeline before it happens, with a reminder task. */
    public static function planMeeting(): Action
    {
        return Action::make('planMeeting')
            ->authorize('update')
            ->label('Plan meeting')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Plan meeting')
            ->fillForm(fn (Lead $record) => [
                'type' => ActivityType::Meeting->value,
                'contact_ids' => static::primaryContactIds($record),
                'staff_ids' => $record->isVisibleTo(auth()->user()) ? [auth()->id()] : [],
                'change_status' => ! in_array($record->stage, [LeadStage::ProposalSent, LeadStage::Negotiation, LeadStage::RequirementsCollected], true),
            ])
            ->schema(fn (Lead $record) => [
                Grid::make(2)->schema([
                    ...BusinessFields::meeting($record),
                    Toggle::make('change_status')->label('Change the lead status to “Meeting Scheduled”')->columnSpanFull()
                        ->visible($record->stage->isOpen() && $record->stage !== LeadStage::MeetingScheduled),
                ]),
            ])
            ->action(function (Lead $record, array $data): void {
                $record->planMeeting(
                    type: ActivityType::from($data['type']),
                    subject: $data['subject'],
                    at: Carbon::parse($data['happened_at']),
                    agenda: $data['agenda'] ?? null,
                    contactIds: $data['contact_ids'] ?? [],
                    staffIds: $data['staff_ids'] ?? [],
                    remind: auth()->user(),
                    changeStatus: $data['change_status'] ?? false,
                );

                Notification::make()->title('Meeting planned')->body('A task reminds you of it.')->success()->send();
            });
    }

    /** Turns a planned meeting into a normal interaction. */
    public static function recordResult(Lead|Client $business): Action
    {
        return Action::make('recordResult')
            ->authorize(fn () => auth()->user()->can('update', $business))
            ->label('Record result')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (Activity $record) => $record->is_planned)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Activity $record) => $record->title())
            ->modalDescription(fn (Activity $record) => $record->agenda ? new HtmlString('Agenda:<br>'.nl2br(e($record->agenda))) : null)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Activity $record) => [
                'type' => $record->type->value,
                'subject' => $record->subject,
                'happened_at' => $record->heldAt(),
                'contact_ids' => $record->contacts->modelKeys(),
                'staff_ids' => $record->staff->modelKeys(),
                ...static::stageAfterTalking($business),
            ])
            ->schema(fn (Activity $record) => static::form($business, $record))
            ->action(function (Activity $record, array $data) use ($business): void {
                $business instanceof Lead ? static::saveForLead($business, $data, $record) : static::saveForClient($business, $data, $record);

                Notification::make()->title('Interaction saved')->success()->send();
            });
    }

    public static function cancelMeeting(Lead|Client $business): Action
    {
        return Action::make('cancelMeeting')
            ->authorize(fn () => auth()->user()->can('update', $business))
            ->label('Cancel meeting')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Activity $record) => $record->is_planned)
            ->requiresConfirmation()
            ->modalDescription('The meeting and its reminder are cancelled. To move it to another day, edit it instead.')
            ->modalSubmitActionLabel('Cancel meeting')
            ->modalCancelActionLabel('Keep it')
            ->action(function (Activity $record): void {
                $record->cancelMeeting();

                Notification::make()->title('Meeting cancelled')->success()->send();
            });
    }

    /** @return array<int, Component> */
    private static function form(Lead|Client $business, ?Activity $meeting = null): array
    {
        return [
            Grid::make(2)->schema([
                ...BusinessFields::interaction($business, $meeting),
                ...($business instanceof Lead ? static::leadOutcome($business, $meeting) : [
                    LeadFields::followUp('follow_up_date')->minDate(today())->columnSpanFull()
                        ->helperText('Adds a follow-up task for you on this date.'),
                ]),
                BusinessFields::interactionDetails($business, $meeting),
            ]),
        ];
    }

    /** @return array<int, int> */
    private static function primaryContactIds(Lead|Client $business): array
    {
        return $business->primaryContact?->is_active ? [$business->primary_contact_id] : [];
    }

    /** @return array<string, LeadStage> */
    private static function stageAfterTalking(Lead|Client $business): array
    {
        return $business instanceof Lead
            ? ['stage' => in_array($business->stage, [LeadStage::New, LeadStage::Lost], true) ? LeadStage::Contacted : $business->stage]
            : [];
    }

    /** @return array<int, Component> */
    private static function leadOutcome(Lead $lead, ?Activity $meeting): array
    {
        // The reminder of the meeting is completed by saving its result.
        $openTasks = $lead->tasks()->open()->whereKeyNot($meeting?->reminders()->pluck('id')->all() ?? [])->orderBy('due_at')->get()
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
    private static function saveForLead(Lead $lead, array $data, ?Activity $meeting = null): void
    {
        DB::transaction(function () use ($lead, $data, $meeting) {
            $lead->completeTasks($data['completed_task_ids'] ?? []);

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
                meeting: $meeting,
                staffIds: $data['staff_ids'] ?? null,
            );

            // Last, because the meeting this is the result of is not cancelled.
            if ($data['cancel_tasks'] ?? false) {
                $lead->cancelOpenTasks();
            }
        });
    }

    /** @param  array<string, mixed>  $data */
    private static function saveForClient(Client $client, array $data, ?Activity $meeting = null): void
    {
        $client->logInteraction(
            Arr::only($data, ['type', 'description', 'client_notes', 'next_action', 'follow_up_date', 'happened_at', ...self::DETAILS]),
            contactIds: $data['contact_ids'] ?? [],
            files: FilesUpload::files($data),
            meeting: $meeting,
        );
    }
}
