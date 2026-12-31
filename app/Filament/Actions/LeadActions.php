<?php

namespace App\Filament\Actions;

use App\Enums\LeadStage;
use App\Enums\PermissionSection;
use App\Enums\ScheduleStatus;
use App\Filament\Forms\FilesUpload;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\LeadConverter;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component as SchemaComponent;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/** Actions on a lead, shared by the lead page, the leads list and the dashboard. */
class LeadActions
{
    /** Opens the page with the questions to ask and room for the answers. */
    public static function call(): Action
    {
        return Action::make('call')
            ->authorize('update')
            ->label('Start meeting')
            ->icon(Heroicon::OutlinedPhone)
            ->color('success')
            ->url(fn (Lead $record) => LeadResource::getUrl('call', ['record' => $record]));
    }

    /** The current status as a button; choosing another one saves it at once. */
    public static function status(Lead $lead): ActionGroup
    {
        return ActionGroup::make(array_map(static::setStatus(...), LeadStage::cases()))
            ->button()
            ->label(fn () => "Status: {$lead->stage->getLabel()}")
            ->icon(Heroicon::ChevronDown)
            ->iconPosition(IconPosition::After)
            ->color(fn () => $lead->stage->getColor())
            ->visible(fn () => auth()->user()->can('update', $lead));
    }

    private static function setStatus(LeadStage $stage): Action
    {
        $action = Action::make("status_{$stage->value}")
            ->authorize('update')
            ->label($stage->getLabel())
            ->color($stage->getColor())
            ->icon(fn (Lead $record) => $record->stage === $stage ? Heroicon::Check : null)
            ->disabled(fn (Lead $record) => $record->stage === $stage)
            ->action(function (Lead $record, array $data) use ($stage): void {
                DB::transaction(function () use ($record, $data, $stage) {
                    $record->update(['stage' => $stage, 'lost_reason' => $data['lost_reason'] ?? null]);

                    if ($data['cancel_plans'] ?? false) {
                        $record->activities()->planned()->get()->each(fn (Activity $plan) => $plan->closeSchedule(ScheduleStatus::Cancelled));
                    }
                });

                Notification::make()->title("Status changed to {$stage->getLabel()}")->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));

        return $stage !== LeadStage::Lost ? $action : $action
            ->modalHeading('Mark this lead as lost')
            ->modalSubmitActionLabel('Mark as lost')
            ->schema(fn (Lead $record) => [
                LeadFields::lostReason(),
                Toggle::make('cancel_plans')->label('Cancel the scheduled meeting')->default(true)
                    ->visible($record->activities()->planned()->exists()),
            ]);
    }

    public static function editBusiness(): Action
    {
        return static::editSection('editBusiness', 'Business information', LeadFields::businessSection(...));
    }

    public static function editRequirements(): Action
    {
        return static::editSection('editRequirements', 'Requirements', LeadFields::requirementsSection(...));
    }

    public static function editContact(): Action
    {
        return static::editSection('editContact', 'Contact information', LeadFields::contactSection(...));
    }

    public static function editStatus(): Action
    {
        return static::editSection('editStatus', 'Status', LeadFields::statusSection(...));
    }

    /** Changes one section of the lead page without leaving it. @param  Closure(Lead): array<int, SchemaComponent>  $fields */
    private static function editSection(string $name, string $heading, Closure $fields): Action
    {
        return Action::make($name)
            ->authorize('update')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->size(Size::Small)
            ->modalHeading($heading)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Lead $record) => $record->attributesToArray())
            ->schema(fn (Lead $record) => [Grid::make(2)->schema($fields($record))])
            ->action(function (Lead $record, array $data): void {
                $record->update($data);

                Notification::make()->title('Saved')->success()->send();
            })
            ->after(fn (Component $livewire) => $livewire->dispatch('profile-updated'));
    }

    /** For analysing what they need outside this application. */
    public static function copy(): CopyAction
    {
        return CopyAction::make('copyEverything')->label('Copy everything');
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
                    ->helperText('Saved in the history of the lead.'),
                Toggle::make('keep_access')->label("{$record->assignee?->name} can still open this lead")
                    ->visible($record->assignee && ! $record->assignee->isAdmin()),
            ])
            ->action(function (Lead $record, array $data, Action $action): void {
                $to = User::findOrFail($data['assigned_to']);
                $record->handOver($to, $data['note'], $data['keep_access'] ?? false);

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

    public static function uploadFiles(): Action
    {
        return Action::make('uploadFiles')
            ->authorize('update')
            ->label('Upload document')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->modalSubmitActionLabel('Save')
            ->schema(fn (Lead $record) => [
                TextInput::make('title')->placeholder('e.g. Cash memo, Price list')->required()->maxLength(240),
                FilesUpload::make($record->storageFolder())->required(),
                Textarea::make('description')->label('Note (optional)')->rows(2)->maxLength(1000),
            ])
            ->action(function (Lead $record, array $data): void {
                $files = FilesUpload::files($data);
                $record->attachFiles($files, $data['title'], $data['description'] ?? null);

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
            ->modalDescription('Creates a project for proposals, payment requests and receipts. Contacts, history and documents are kept.')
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
}
