<?php

namespace App\Filament\Actions;

use App\Enums\DocumentCategory;
use App\Enums\LeadStage;
use App\Enums\PermissionSection;
use App\Filament\Forms\FilesUpload;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\LeadConverter;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Actions on a lead, shared by the lead page, the leads list and the dashboard. */
class LeadActions
{
    public static function updateBusiness(): Action
    {
        return static::updateAnswers('updateBusiness', 'Update business', LeadFields::understanding(...), array_diff(array_keys(Lead::REQUIREMENTS), Lead::SUMMARY));
    }

    public static function updateRequirements(): Action
    {
        return static::updateAnswers('updateRequirements', 'Update summary', LeadFields::requirements(...), Lead::SUMMARY);
    }

    /** @param  array<int, string>  $fields */
    private static function updateAnswers(string $name, string $label, Closure $schema, array $fields): Action
    {
        return Action::make($name)
            ->authorize('update')
            ->label($label)
            ->icon(Heroicon::OutlinedPencilSquare)
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Lead $record) => $record->only($fields))
            ->schema(fn () => [Grid::make(2)->schema($schema())])
            ->action(function (Lead $record, array $data) use ($fields): void {
                $record->update(Arr::only($data, $fields));

                Notification::make()->title('Saved')->success()->send();
            });
    }

    /** Opens WhatsApp with the requirements and missing papers already typed. */
    public static function whatsappSummary(): Action
    {
        return Action::make('whatsappSummary')
            ->label('WhatsApp summary')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->visible(fn (Lead $record) => (bool) $record->whatsappUrl())
            ->url(fn (Lead $record) => $record->whatsappUrl($record->whatsappSummary()), shouldOpenInNewTab: true);
    }

    public static function whatsappChat(): Action
    {
        return Action::make('whatsappChat')
            ->label('Open WhatsApp chat')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->visible(fn (Lead $record) => (bool) $record->whatsappUrl())
            ->url(fn (Lead $record) => $record->whatsappUrl(), shouldOpenInNewTab: true);
    }

    public static function messengerChat(): Action
    {
        return Action::make('messengerChat')
            ->label('Open Messenger chat')
            ->icon(Heroicon::OutlinedChatBubbleOvalLeft)
            ->color('gray')
            ->visible(fn (Lead $record) => (bool) $record->messenger_url)
            ->url(fn (Lead $record) => $record->messenger_url, shouldOpenInNewTab: true);
    }

    /** Gives the lead to a colleague and tells them where things stand. */
    public static function handOver(): Action
    {
        return Action::make('handOver')
            ->authorize('handOver')
            ->label('Hand over')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalDescription(fn (Lead $record) => $record->isConverted() ? 'The client and project stay with the person they are assigned to.' : null)
            ->modalSubmitActionLabel('Hand over')
            ->schema(fn (Lead $record) => [
                Select::make('assigned_to')->label('New person')->required()->searchable()
                    ->options(fn () => static::colleagues()->except($record->assigned_to)),
                Textarea::make('note')->label('Handover note')->placeholder('Where things stand, what was promised and what comes next')
                    ->required()->rows(4)->maxLength(10000)
                    ->helperText('Saved in the conversation history.'),
                Toggle::make('move_tasks')->label("Also hand over the open tasks of {$record->assignee?->name}")->default(true)
                    ->visible($record->assignee && $record->tasks()->open()->where('assigned_to', $record->assigned_to)->exists()),
                Toggle::make('keep_access')->label("{$record->assignee?->name} can still open this lead")
                    ->visible($record->assignee && ! $record->assignee->isAdmin()),
            ])
            ->action(function (Lead $record, array $data, Action $action): void {
                $to = User::findOrFail($data['assigned_to']);
                $record->handOver($to, $data['note'], $data['move_tasks'] ?? false, $data['keep_access'] ?? false);

                Notification::make()->title("Lead handed over to {$to->name}")->success()->send();

                if (! $record->isVisibleTo(auth()->user())) {
                    $action->redirect(LeadResource::getUrl('index'));
                }
            });
    }

    /** Lets colleagues open and work on a lead that stays with its assigned person. */
    public static function share(): Action
    {
        return Action::make('share')
            ->authorize('handOver')
            ->label('Share with colleagues')
            ->icon(Heroicon::OutlinedUserGroup)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Lead $record) => [
                'participant_ids' => $record->participants()->pluck('users.id')->intersect(static::colleagues()->keys())->values()->all(),
            ])
            ->schema(fn (Lead $record) => [
                Select::make('participant_ids')->label('Colleagues')->multiple()->searchable()
                    ->options(fn () => static::colleagues()->except($record->assigned_to))
                    ->helperText('They can open this lead with the permissions of their own role. Admins can open every lead.'),
            ])
            ->action(function (Lead $record, array $data): void {
                $record->participants()->sync($data['participant_ids'] ?? []);
                $record->unsetRelation('participants');

                Notification::make()->title('Saved')->success()->send();
            });
    }

    /** Active people whose role can open leads. @return Collection<int, string> */
    private static function colleagues(): Collection
    {
        return User::where('is_active', true)->with('accessRole')->orderBy('name')->get()
            ->filter(fn (User $user) => $user->hasPermission(PermissionSection::Leads))
            ->pluck('name', 'id');
    }

    /** Upload many photos or files at once. */
    public static function uploadFiles(): Action
    {
        return Action::make('uploadFiles')
            ->authorize('update')
            ->label('Upload documents')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->modalHeading('Upload documents')
            ->modalSubmitActionLabel('Save')
            ->schema(fn (Lead $record) => [
                FilesUpload::make($record->storageFolder())->required(),
                Select::make('category')->options(DocumentCategory::forLeads())->required()->native(false),
                TextInput::make('title')->label('Name')->placeholder('Leave empty to use the file name')->maxLength(240),
                Textarea::make('description')->rows(2)->maxLength(1000),
                Select::make('document_request_id')
                    ->label('Checklist item')
                    ->options($record->documentRequests()->pending()->orderBy('name')->pluck('name', 'id'))
                    ->helperText('Choosing an item marks it as received.')
                    ->native(false)
                    ->visible($record->documentRequests()->pending()->exists()),
            ])
            ->action(function (Lead $record, array $data): void {
                $files = FilesUpload::files($data);

                $record->attachFiles(
                    $files,
                    request: $record->documentRequests()->find($data['document_request_id'] ?? null),
                    category: DocumentCategory::from($data['category']),
                    title: $data['title'] ?? null,
                    description: $data['description'] ?? null,
                );

                Notification::make()->title(count($files).' file(s) saved')->success()->send();
            });
    }

    /** Creates the client and project, then opens the project ready for a proposal or payment request. */
    public static function convert(): Action
    {
        return Action::make('convert')
            ->authorize(fn (Lead $record) => static::canConvert($record))
            ->label('Convert to client')
            ->icon(Heroicon::OutlinedArrowRightCircle)
            ->visible(fn (Lead $record) => ! $record->isConverted() && $record->stage !== LeadStage::Lost)
            ->modalDescription('Creates a project for proposals, payment requests and receipts. Contacts, interactions, tasks, requirements and documents are kept.')
            ->modalSubmitActionLabel('Convert')
            ->fillForm(fn (Lead $record) => [
                'client_id' => $matchingId = static::ownMatchingClient($record)?->id,
                'is_existing_client' => (bool) $matchingId,
                'company_name' => $record->business_name ?: $record->name,
                'project_name' => trim(($record->business_name ?: $record->name).' '.($record->interest ?: 'Software')),
                'type' => $record->interest,
                'total_value' => 0,
            ])
            ->schema([
                Toggle::make('is_existing_client')
                    ->label('This business is already our client')
                    ->helperText('Leave this off to create a new client. It turns on by itself when the phone, WhatsApp or email matches a client.')
                    ->live(),
                Select::make('client_id')
                    ->label('Which client?')
                    ->options(fn () => Client::visibleTo(auth()->user())->orderBy('company_name')->pluck('company_name', 'id'))
                    ->searchable()
                    ->required()
                    ->helperText('The new project is added to this client.')
                    ->visible(fn (Get $get) => (bool) $get('is_existing_client')),
                TextInput::make('company_name')->label('Company / client name')->required()->maxLength(255)
                    ->visible(fn (Get $get) => ! $get('is_existing_client')),
                TextInput::make('project_name')->required()->maxLength(255),
                TextInput::make('type')->label('Project type')->datalist(Project::TYPES)->maxLength(255),
                TextInput::make('total_value')->label('Total project value')->numeric()->prefix('৳')->minValue(0)->default(0)->required()
                    ->visible(fn () => auth()->user()->canSeeMoney()),
            ])
            ->action(function (Lead $record, array $data, Action $action): void {
                // Converting anyway would add the same client a second time.
                if (blank($data['client_id'] ?? null) && LeadConverter::matchingClient($record) && ! static::ownMatchingClient($record)) {
                    Notification::make()->title('We already have this client')
                        ->body('The client is not assigned to you. Ask an admin to assign the client to you or to convert this lead.')
                        ->warning()->persistent()->send();
                    $action->halt();
                }

                $project = LeadConverter::convert($record, $data);

                Notification::make()->title("Project {$project->code} created")->success()->send();
                $action->redirect(ProjectResource::getUrl('view', ['record' => $project]));
            });
    }

    public static function changeStatus(): Action
    {
        return Action::make('changeStatus')
            ->authorize('update')
            ->label('Change status')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->fillForm(fn (Lead $record) => [
                'stage' => $record->stage,
                'lost_reason' => $record->lost_reason,
                'follow_up_date' => $record->nextTask?->due_at->toDateString(),
            ])
            ->schema(fn (Lead $record) => [
                ...static::statusFields($record),
                LeadFields::followUp('follow_up_date')
                    ->helperText($record->nextTask ? "Moves the task “{$record->nextTask->title}”." : 'Adds a follow-up task on this date.')
                    ->required(fn (Get $get) => static::stage($get('stage')) === LeadStage::FollowUpLater)
                    ->visible(fn (Get $get) => (bool) static::stage($get('stage'))?->isOpen()),
            ])
            ->action(fn (Lead $record, array $data) => DB::transaction(function () use ($record, $data) {
                $record->update(['stage' => $data['stage'], 'lost_reason' => $data['lost_reason'] ?? null]);

                if (filled($data['follow_up_date'] ?? null)) {
                    $record->rescheduleNextTask(Carbon::parse($data['follow_up_date']));
                }

                if ($data['cancel_tasks'] ?? false) {
                    $record->cancelOpenTasks();
                }
            }));
    }

    /** Converting creates a client and a project, so it needs permission for both. */
    public static function canConvert(Lead $lead): bool
    {
        $user = auth()->user();

        return $user->can('update', $lead) && $user->can('create', Client::class) && $user->can('create', Project::class);
    }

    private static function ownMatchingClient(Lead $lead): ?Client
    {
        return LeadConverter::matchingClient($lead, Client::visibleTo(auth()->user()));
    }

    /** @return array<int, Component> */
    public static function statusFields(Lead $lead): array
    {
        return [
            Select::make('stage')->label('Lead status')->options(LeadStage::class)->required()->native(false)->live(),
            TextInput::make('lost_reason')->label('Why was it lost?')->placeholder('e.g. Budget too low')->maxLength(255)
                ->visible(fn (Get $get) => static::stage($get('stage')) === LeadStage::Lost),
            Toggle::make('cancel_tasks')->label('Cancel the open tasks and planned meetings')->default(true)
                ->visible(fn (Get $get) => static::stage($get('stage')) === LeadStage::Lost
                    && ($lead->tasks()->open()->exists() || $lead->activities()->planned()->exists())),
        ];
    }

    public static function stage(LeadStage|string|null $stage): ?LeadStage
    {
        return is_string($stage) ? LeadStage::tryFrom($stage) : $stage;
    }
}
