<?php

namespace App\Filament\Actions;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentRequest;
use App\Models\Lead;
use App\Models\Project;
use App\Services\LeadConverter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/** Actions on a lead, shared by the lead page, the leads list and the dashboard. */
class LeadActions
{
    /** The guided call form: questions, papers to ask for and the next follow-up. */
    public static function logCall(): Action
    {
        return Action::make('logCall')
            ->label('Log call')
            ->icon(Heroicon::OutlinedPhone)
            ->color('success')
            ->slideOver()
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (Lead $record) => "Call with {$record->label()}")
            ->modalDescription('Fill this in during the call, or within five minutes of hanging up.')
            ->modalSubmitActionLabel('Save call')
            ->fillForm(fn (Lead $record) => [
                ...$record->only(array_keys(Lead::REQUIREMENTS)),
                'type' => ActivityType::Call,
                'request_documents' => [],
            ])
            ->schema([
                ...LeadFields::questions(),
                Section::make('6. Papers to ask for')
                    ->schema([
                        TagsInput::make('request_documents')
                            ->hiddenLabel()
                            ->suggestions(DocumentRequest::COMMON)
                            ->placeholder('Cash memo, invoice, monthly report…')
                            ->helperText('Added to the document checklist.')
                            ->nestedRecursiveRules(['string', 'max:255']),
                    ]),
                Section::make('7. Finish')
                    ->columns(2)
                    ->schema([
                        Select::make('type')->label('Contacted by')
                            ->options(collect(ActivityType::contacts())->mapWithKeys(fn (ActivityType $type) => [$type->value => $type->getLabel()]))
                            ->required()
                            ->native(false),
                        LeadFields::followUp()
                            ->minDate(today())
                            ->required(fn (Get $get, Lead $record) => ! $get('is_lost') && $record->stage !== LeadStage::Won)
                            ->visible(fn (Get $get, Lead $record) => ! $get('is_lost') && $record->stage !== LeadStage::Won),
                        Textarea::make('summary')->label('What was discussed')->rows(3)->maxLength(5000)->columnSpanFull(),
                        Toggle::make('is_lost')->label('Not interested, close this lead')->live()
                            ->visible(fn (Lead $record) => $record->stage !== LeadStage::Won),
                        TextInput::make('lost_reason')->label('Why?')->placeholder('e.g. Budget too low')->maxLength(255)
                            ->visible(fn (Get $get) => (bool) $get('is_lost')),
                    ]),
            ])
            ->action(function (Lead $record, array $data): void {
                $type = $data['type'];

                $record->logContact(
                    type: $type instanceof ActivityType ? $type : ActivityType::from($type),
                    summary: $data['summary'] ?? null,
                    nextFollowUp: filled($data['next_follow_up_date'] ?? null) ? Carbon::parse($data['next_follow_up_date']) : null,
                    answers: Arr::only($data, array_keys(Lead::REQUIREMENTS)),
                    requestedDocuments: $data['request_documents'] ?? [],
                    isLost: (bool) ($data['is_lost'] ?? false),
                    lostReason: $data['lost_reason'] ?? null,
                );

                $notification = Notification::make()->title('Call saved')->success();

                if ($record->stage->isOpen()) {
                    $notification
                        ->body('Send the WhatsApp summary now so the client can confirm it.')
                        ->actions([
                            Action::make('whatsapp')->label('Send summary')->button()
                                ->url($record->whatsappUrl($record->whatsappSummary()), shouldOpenInNewTab: true),
                        ])
                        ->persistent();
                }

                $notification->send();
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
    public static function uploadFiles(Lead|\Closure $lead): Action
    {
        return Action::make('uploadFiles')
            ->label('Upload files')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->modalHeading('Upload photos and files')
            ->modalSubmitActionLabel('Save files')
            ->schema(fn () => [
                Select::make('document_request_id')
                    ->label('What are these?')
                    ->options(value($lead)->documentRequests()->orderBy('name')->pluck('name', 'id'))
                    ->placeholder('Not on the checklist')
                    ->helperText('Choosing an item marks it as received.')
                    ->native(false),
                FileUpload::make('files')
                    ->label('Photos / files')
                    ->multiple()
                    ->disk(Document::DISK)
                    ->directory('leads/'.value($lead)->getKey())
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
            ])
            ->action(function (array $data) use ($lead): void {
                $record = value($lead);
                $files = collect($data['files'])
                    ->mapWithKeys(fn (string $path) => [$path => $data['file_names'][$path] ?? basename($path)])
                    ->all();

                $record->attachFiles($files, $record->documentRequests()->find($data['document_request_id'] ?? null));

                Notification::make()->title(count($files).' file(s) saved')->success()->send();
            });
    }

    /** Creates the client and project, then opens the project ready for a proposal. */
    public static function convert(): Action
    {
        return Action::make('convert')
            ->label('Convert to client')
            ->icon(Heroicon::OutlinedArrowRightCircle)
            ->visible(fn (Lead $record) => ! $record->isConverted() && $record->stage !== LeadStage::Lost)
            ->modalDescription('Requirements, files and history move to the new project.')
            ->modalSubmitActionLabel('Convert')
            ->fillForm(fn (Lead $record) => [
                'client_id' => $record->client_id ?? Client::where('phone', $record->phone)->value('id'),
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
                    ->live(),
                TextInput::make('company_name')->label('Company / client name')->required()->maxLength(255)
                    ->visible(fn (Get $get) => blank($get('client_id'))),
                TextInput::make('project_name')->required()->maxLength(255),
                TextInput::make('type')->label('Project type')->datalist(Project::TYPES)->maxLength(255),
                TextInput::make('total_value')->label('Total project value')->numeric()->prefix('৳')->minValue(0)->default(0)->required(),
            ])
            ->action(function (Lead $record, array $data, Action $action): void {
                $project = LeadConverter::convert($record, $data);

                Notification::make()->title("Project {$project->code} created")->success()->send();
                $action->redirect(ProjectResource::getUrl('view', ['record' => $project]));
            });
    }

    public static function changeStage(): Action
    {
        return Action::make('changeStage')
            ->label('Change stage')
            ->icon(Heroicon::OutlinedArrowPath)
            ->fillForm(fn (Lead $record) => ['stage' => $record->stage, 'lost_reason' => $record->lost_reason])
            ->schema([
                Select::make('stage')->options(LeadStage::class)->required()->native(false)->live(),
                TextInput::make('lost_reason')->label('Why was it lost?')->maxLength(255)
                    ->visible(fn (Get $get) => in_array($get('stage'), [LeadStage::Lost, LeadStage::Lost->value], true)),
            ])
            ->action(fn (Lead $record, array $data) => $record->update($data));
    }
}
