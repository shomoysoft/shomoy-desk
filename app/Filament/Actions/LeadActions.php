<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\LeadStage;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Client;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/** Actions on a lead, shared by the lead page, the leads list and the dashboard. */
class LeadActions
{
    /** Records a call, chat or meeting, and sets the next follow-up and status. */
    public static function addCommunication(): Action
    {
        return Action::make('addCommunication')
            ->authorize('update')
            ->label('Add communication')
            ->icon(Heroicon::OutlinedPhone)
            ->color('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Lead $record) => "Communication with {$record->label()}")
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Lead $record) => [
                'type' => ActivityType::Call->value,
                'happened_at' => now(),
                'stage' => in_array($record->stage, [LeadStage::New, LeadStage::Lost], true) ? LeadStage::Contacted : $record->stage,
            ])
            ->schema(fn () => [
                Grid::make(2)->schema([
                    ...LeadFields::communication(),
                    ...static::statusFields(),
                    LeadFields::followUp('follow_up_date')
                        ->minDate(today())
                        ->required()
                        ->visible(fn (Get $get) => (bool) static::stage($get('stage'))?->isOpen()),
                ]),
            ])
            ->action(function (Lead $record, array $data): void {
                $record->logContact(
                    type: ActivityType::from($data['type']),
                    summary: $data['description'],
                    nextFollowUp: static::date($data['follow_up_date'] ?? null),
                    clientNotes: $data['client_notes'] ?? null,
                    nextAction: $data['next_action'] ?? null,
                    stage: static::stage($data['stage']),
                    lostReason: $data['lost_reason'] ?? null,
                    at: Carbon::parse($data['happened_at']),
                );

                Notification::make()->title('Communication saved')->success()->send();
            });
    }

    public static function updateRequirements(): Action
    {
        return Action::make('updateRequirements')
            ->authorize('update')
            ->label('Update requirements')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (Lead $record) => $record->only(array_keys(Lead::REQUIREMENTS)))
            ->schema(fn () => [Grid::make(2)->schema(LeadFields::requirements())])
            ->action(function (Lead $record, array $data): void {
                $record->update(Arr::only($data, array_keys(Lead::REQUIREMENTS)));

                Notification::make()->title('Requirements saved')->success()->send();
            });
    }

    /** Opens WhatsApp with the requirements and missing papers already typed. */
    public static function whatsappSummary(): Action
    {
        return Action::make('whatsappSummary')
            ->label('WhatsApp summary')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->url(fn (Lead $record) => $record->whatsappUrl($record->whatsappSummary()), shouldOpenInNewTab: true);
    }

    public static function whatsappChat(): Action
    {
        return Action::make('whatsappChat')
            ->label('Open WhatsApp chat')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->url(fn (Lead $record) => $record->whatsappUrl(), shouldOpenInNewTab: true);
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
                FileUpload::make('files')
                    ->label('Photos / files')
                    ->multiple()
                    ->disk(Document::DISK)
                    ->directory('leads/'.$record->getKey())
                    ->visibility('private')
                    ->storeFileNamesIn('file_names')
                    ->acceptedFileTypes([
                        'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf',
                        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'text/csv', 'text/plain',
                    ])
                    ->maxSize(12288)
                    ->maxFiles(20)
                    ->helperText('Up to 20 photos, PDF, Word or Excel files, 12 MB each.')
                    ->required(),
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
                $files = collect($data['files'])
                    ->mapWithKeys(fn (string $path) => [$path => $data['file_names'][$path] ?? basename($path)])
                    ->all();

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
            ->authorize(fn (Lead $record) => auth()->user()->can('update', $record)
                && auth()->user()->can('create', Client::class)
                && auth()->user()->can('create', Project::class))
            ->label('Convert to client')
            ->icon(Heroicon::OutlinedArrowRightCircle)
            ->visible(fn (Lead $record) => ! $record->isConverted() && $record->stage !== LeadStage::Lost)
            ->modalDescription('Creates a project for proposals, payment requests and receipts. Communications, requirements and documents are kept.')
            ->modalSubmitActionLabel('Convert')
            ->fillForm(fn (Lead $record) => [
                'client_id' => LeadConverter::matchingClient($record)?->id,
                'company_name' => $record->business_name ?: $record->name,
                'project_name' => trim(($record->business_name ?: $record->name).' '.($record->interest ?: 'Software')),
                'type' => $record->interest,
                'total_value' => 0,
            ])
            ->schema([
                Select::make('client_id')
                    ->label('Existing client')
                    ->options(fn () => Client::orderBy('company_name')->pluck('company_name', 'id'))
                    ->searchable()
                    ->placeholder('Create a new client')
                    ->helperText('Selected for you when the phone, WhatsApp or email matches a client.')
                    ->live(),
                TextInput::make('company_name')->label('Company / client name')->required()->maxLength(255)
                    ->visible(fn (Get $get) => blank($get('client_id'))),
                TextInput::make('project_name')->required()->maxLength(255),
                TextInput::make('type')->label('Project type')->datalist(Project::TYPES)->maxLength(255),
                TextInput::make('total_value')->label('Total project value')->numeric()->prefix('৳')->minValue(0)->default(0)->required()
                    ->visible(fn () => auth()->user()->canSeeMoney()),
            ])
            ->action(function (Lead $record, array $data, Action $action): void {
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
                'follow_up_date' => $record->next_follow_up_date,
            ])
            ->schema(fn () => [
                ...static::statusFields(),
                LeadFields::followUp('follow_up_date')
                    ->required(fn (Get $get) => static::stage($get('stage')) === LeadStage::FollowUpLater)
                    ->visible(fn (Get $get) => (bool) static::stage($get('stage'))?->isOpen()),
            ])
            ->action(fn (Lead $record, array $data) => $record->update([
                'stage' => $data['stage'],
                'lost_reason' => $data['lost_reason'] ?? null,
                'next_follow_up_date' => $data['follow_up_date'] ?? null,
            ]));
    }

    /** Gives the selected leads to one person. */
    public static function assign(): BulkAction
    {
        return BulkAction::make('assign')
            ->authorize(fn () => auth()->user()->isAdmin())
            ->label('Assign to')
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalSubmitActionLabel('Assign')
            ->schema([
                Select::make('assigned_to')->label('Person')->required()->searchable()
                    ->options(fn () => User::where('is_active', true)->orderBy('name')->pluck('name', 'id')),
            ])
            ->action(function (Collection $records, array $data): void {
                $records->each(fn (Lead $lead) => $lead->update(['assigned_to' => $data['assigned_to']]));

                Notification::make()->title($records->count().' lead(s) assigned')->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /** @return array<int, Component> */
    private static function statusFields(): array
    {
        return [
            Select::make('stage')->label('Lead status')->options(LeadStage::class)->required()->native(false)->live(),
            TextInput::make('lost_reason')->label('Why was it lost?')->placeholder('e.g. Budget too low')->maxLength(255)
                ->visible(fn (Get $get) => static::stage($get('stage')) === LeadStage::Lost),
        ];
    }

    private static function stage(LeadStage|string|null $stage): ?LeadStage
    {
        return is_string($stage) ? LeadStage::tryFrom($stage) : $stage;
    }

    private static function date(?string $date): ?Carbon
    {
        return filled($date) ? Carbon::parse($date) : null;
    }
}
