<?php

namespace App\Filament\Resources\Leads;

use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Filament\Actions\AssignAction;
use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\Pages\CallLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\ProposalsRelationManager;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Shared\BusinessProfile;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\LeadQuestionAnswer;
use App\Models\Proposal;
use App\Models\Task;
use App\Support\Country;
use App\Support\PhoneNumber;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use UnitEnum;

class LeadResource extends Resource
{
    /** Characters of a name or note shown in the list. */
    private const LIST_LENGTH = 50;

    protected static ?string $model = Lead::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static string|UnitEnum|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 0;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'business_name', 'phone', 'whatsapp', 'email', 'contacts.name', 'contacts.phone'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->label();
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter(['Phone' => $record->phone, 'Status' => $record->stage->getLabel()]);
    }

    public static function getGlobalSearchResults(string $search): Collection
    {
        return parent::getGlobalSearchResults(PhoneNumber::searchTerm($search));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(LeadFields::form());
    }

    /** The lead page: who they are, what was said, what they need, the people and the papers. */
    public static function infolist(Schema $schema): Schema
    {
        [$meetings, $contacts] = BusinessProfile::tabs(ViewLead::class);

        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Lead')
                    ->contained(false)
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Overview')->icon(Heroicon::OutlinedBuildingOffice2)->columns(['lg' => 3])->schema([
                            Group::make([
                                static::business(),
                                BusinessProfile::recentInteractions(),
                                BusinessProfile::unansweredCalls(),
                            ])->columnSpan(['lg' => 2]),
                            Group::make([
                                static::status(),
                                static::contact(),
                            ]),
                        ]),
                        $meetings,
                        Tab::make('Requirements')->icon(Heroicon::OutlinedClipboardDocumentList)->schema([
                            static::requirements(),
                            static::answers(),
                            static::earlierNotes(),
                        ]),
                        $contacts,
                        Tab::make('Documents')->icon(Heroicon::OutlinedPaperClip)
                            ->badge(fn (Lead $record) => $record->documents()->count() ?: null)
                            ->schema([BusinessProfile::panel(FilesRelationManager::class, ViewLead::class)]),
                        Tab::make('Proposals')->icon(Heroicon::OutlinedDocumentText)
                            ->visible(fn (Lead $record) => $record->isConverted() && auth()->user()->can('viewAny', Proposal::class))
                            ->schema([BusinessProfile::panel(ProposalsRelationManager::class, ViewLead::class)]),
                    ]),
            ]);
    }

    private static function business(): Section
    {
        return Section::make('Business information')
            ->key('business')
            ->headerActions([LeadActions::editBusiness()])
            ->columns(2)
            ->schema([
                TextEntry::make('business_name')->placeholder('—')->weight('bold'),
                TextEntry::make('business_type')->placeholder('—'),
                TextEntry::make('interest')->label('Service they need')->badge()->placeholder('—')->columnSpanFull()
                    ->state(fn (Lead $record) => $record->services()),
                BusinessProfile::longText('business_overview', Lead::REQUIREMENTS['business_overview']),
                BusinessProfile::longText('solution_needed', Lead::REQUIREMENTS['solution_needed']),
                TextEntry::make('budget')->placeholder('—'),
                TextEntry::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('—'),
                TextEntry::make('website')->visible(fn (?string $state) => filled($state))->url(fn (?string $state) => $state, shouldOpenInNewTab: true),
                BusinessProfile::longText('notes', 'General notes')->visible(fn (Lead $record) => filled($record->notes)),
            ]);
    }

    private static function status(): Section
    {
        return Section::make('Status')
            ->key('status')
            ->headerActions([LeadActions::editStatus()])
            ->schema([
                TextEntry::make('stage')->label('Status')->badge()
                    ->helperText(fn (Lead $record) => static::outcome($record)),
                TextEntry::make('next_schedule')->label('Next meeting')->weight('bold')->placeholder('Nothing planned')
                    ->state(fn (Lead $record) => $record->nextSchedule?->happened_at)->dateTime('d M Y, h:i A')
                    ->helperText(fn (Lead $record) => $record->nextSchedule?->title()),
                TextEntry::make('assignee.name')->label('Assigned person')->placeholder('Nobody'),
                TextEntry::make('participants.name')->label('Shared with')->badge()->color('gray')
                    ->visible(fn (Lead $record) => $record->participants->isNotEmpty()),
                TextEntry::make('source')->label('Lead source'),
                TextEntry::make('project.code')->label('Project')->color('primary')
                    ->url(fn (Lead $record) => $record->project && auth()->user()->can('view', $record->project) ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                    ->visible(fn (Lead $record) => $record->isConverted()),
            ]);
    }

    private static function contact(): Section
    {
        return Section::make('Contact information')
            ->key('contact')
            ->headerActions([LeadActions::editContact()])
            ->schema([
                TextEntry::make('name')->label('Contact person')->placeholder('—')->weight('bold')
                    ->state(fn (Lead $record) => $record->name ?: null)
                    ->helperText(fn (Lead $record) => $record->primaryContact?->designation),
                TextEntry::make('phone')->label('Phone number')->placeholder('—')->copyable()
                    ->state(fn (Lead $record) => $record->phone ?: null)
                    ->url(fn (?string $state) => $state ? "tel:{$state}" : null),
                TextEntry::make('whatsapp')->label('WhatsApp')->visible(fn (?string $state) => filled($state))
                    ->url(fn (Lead $record) => $record->whatsappUrl(), shouldOpenInNewTab: true),
                TextEntry::make('email')->placeholder('—')->copyable()->url(fn (?string $state) => $state ? "mailto:{$state}" : null),
                TextEntry::make('messenger_url')->label('Messenger')->color('primary')->limit(40)
                    ->visible(fn (?string $state) => filled($state))
                    ->url(fn (?string $state) => $state, shouldOpenInNewTab: true),
                TextEntry::make('country')->placeholder('—')->formatStateUsing(fn (string $state) => Country::name($state)),
                TextEntry::make('address')->placeholder('—'),
            ]);
    }

    /** What we need to know to write a product overview or SRS. */
    private static function requirements(): Section
    {
        $isEmpty = fn (Lead $record) => collect($record->only(Lead::REQUIREMENT_DETAILS))->filter()->isEmpty();

        return Section::make('Requirements')
            ->key('requirements')
            ->description('Collect here what you learn in the meetings, as the basis for the product overview or SRS.')
            ->headerActions([LeadActions::editRequirements()])
            ->schema([
                TextEntry::make('no_requirements')->hiddenLabel()->placeholder('Nothing written yet. Press "Edit" to add the problems, the features they want and their business rules.')
                    ->visible($isEmpty),
                ...array_map(fn (string $field) => BusinessProfile::longText($field, Lead::REQUIREMENTS[$field])
                    ->visible(fn (Lead $record) => filled($record->{$field})), Lead::REQUIREMENT_DETAILS),
            ]);
    }

    /** Separate requirements and tasks from before the page was simplified. They can be read, but none are added any more. */
    private static function earlierNotes(): Section
    {
        return Section::make('Earlier notes')
            ->description('Written before this page was simplified. Kept for reference only.')
            ->collapsible()
            ->visible(fn (Lead $record) => $record->requirements()->exists() || $record->earlierTasks()->exists())
            ->schema([
                BusinessProfile::earlierRequirements(),
                TextEntry::make('earlier_tasks')->label('Tasks that were closed')->listWithLineBreaks()->html()->columnSpanFull()
                    ->visible(fn (Lead $record) => $record->earlierTasks()->exists())
                    ->state(fn (Lead $record) => $record->earlierTasks()->oldest('id')->get()->map(fn (Task $task) => implode('<br>', array_filter([
                        '<strong>'.e($task->title).'</strong> ('.e($task->status->getLabel()).')',
                        nl2br(e($task->description)),
                        $task->completion_notes ? 'Result: '.nl2br(e($task->completion_notes)) : null,
                    ])))->all()),
            ]);
    }

    /** What the lead told us, for whoever calls next. */
    private static function answers(): Section
    {
        return Section::make('Questions and answers')
            ->headerActions([
                LeadActions::call()->label('Edit')->icon(Heroicon::OutlinedPencilSquare)->color('gray')->size(Size::Small),
            ])
            ->collapsible()
            ->schema([
                TextEntry::make('answers')->hiddenLabel()->placeholder('No questions answered yet. Press "Start meeting" to open them.')->listWithLineBreaks()->html()
                    ->state(fn (Lead $record) => static::questionLines($record)),
            ]);
    }

    /** @return array<int, string> Safe HTML */
    private static function questionLines(Lead $lead): array
    {
        $answer = fn (LeadQuestionAnswer $answer) => nl2br(e($answer->answer ?? 'Not answered')).($answer->notes ? ' <em>('.nl2br(e($answer->notes)).')</em>' : '');

        return $lead->questions()->with(['answers', 'followUps'])->get()
            ->map(fn (LeadQuestion $question) => collect(['<strong>'.e($question->text).'</strong>'])
                ->push($question->answers->isEmpty() ? 'Not answered' : $answer($question->answers->first()))
                ->concat($question->answers->skip(1)->map(fn (LeadQuestionAnswer $earlier) => 'Earlier answer: '.$answer($earlier)))
                ->concat($question->followUps->map(fn (LeadQuestionAnswer $followUp) => e($followUp->clarification).' '.$answer($followUp)))
                ->implode('<br>'))
            ->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['assignee', 'participants', 'latestCommunication'])->withSchedule()->withUnansweredCalls())
            ->defaultSort(fn (Builder $query, ListLeads $livewire) => $livewire->activeTab === 'not_answering'
                ? $query->orderByDesc('open_unanswered_calls_count')->orderByDesc('id')
                : $query->orderByRaw('next_schedule_at IS NULL')->orderBy('next_schedule_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('business_name')->label('Business / client')->searchable(['business_name', 'name'])->sortable()->weight('bold')->wrap()
                    ->state(fn (Lead $record) => $record->businessName())->limit(self::LIST_LENGTH)
                    ->description(fn (Lead $record) => implode(' · ', array_filter([
                        $record->assignee ? "Assigned to {$record->assignee->name}" : 'Not assigned', static::outcome($record),
                    ])))
                    ->tooltip(fn (Lead $record) => static::fullText($record->businessName())),
                SelectColumn::make('stage')->label('Status')->options(static::statusOptions())->allowOptionsHtml()->native(false)->selectablePlaceholder(false)->sortable()
                    ->extraAttributes(['style' => 'min-width: 10.5rem'])
                    ->disabled(fn (Lead $record) => ! auth()->user()->can('update', $record))
                    ->afterStateUpdated(fn (Lead $record) => Notification::make()->title("Status changed to {$record->stage->getLabel()}")->success()->send()),
                // Decides who in the team should call.
                TextColumn::make('interest')->label('Service they need')->placeholder('Not known yet')
                    ->badge(fn (Lead $record) => $record->services() !== [])->color(fn (Lead $record) => $record->services() ? 'primary' : null)
                    ->searchable(['interest', 'solution_needed'])->wrap()
                    ->state(fn (Lead $record) => $record->services() ?: Str::limit(Str::squish($record->solution_needed ?? ''), self::LIST_LENGTH) ?: null)
                    ->description(fn (Lead $record) => $record->services() ? Str::limit(Str::squish($record->solution_needed ?? ''), self::LIST_LENGTH) ?: null : null)
                    ->tooltip(fn (Lead $record) => static::fullText($record->solution_needed)),
                TextColumn::make('name')->label('Contact person')->placeholder('—')->sortable()->searchable(['name', 'phone', 'whatsapp'])->wrap()
                    ->state(fn (Lead $record) => $record->name ?: $record->phone ?: null)->limit(self::LIST_LENGTH)
                    ->description(fn (Lead $record) => $record->name ? $record->phone : null)
                    ->tooltip(fn (Lead $record) => static::fullText($record->name)),
                TextColumn::make('next_schedule_at')->label('Next meeting')->dateTime('d M Y, h:i A')->placeholder('—')->sortable()->wrap()
                    ->description(fn (Lead $record) => $record->nextSchedule ? Str::limit($record->nextSchedule->title(), 28) : null),
                BusinessProfile::unansweredCallsColumn(),
                TextColumn::make('last_contact_at')->label('Last contact')->since()->placeholder('Never')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('client_notes')->label('Notes')->placeholder('No notes')->wrap()->toggleable()
                    ->state(fn (Lead $record) => Str::limit(static::noteLines($record)[0] ?? '', self::LIST_LENGTH) ?: null)
                    ->description(fn (Lead $record) => Str::limit(static::noteLines($record)[1] ?? '', self::LIST_LENGTH) ?: null)
                    ->tooltip(fn (Lead $record) => Str::limit(implode(' | ', static::noteLines($record)), 600) ?: null),
                TextColumn::make('country')->formatStateUsing(fn (string $state) => Country::name($state))->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('Nobody')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Added')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('mine')->label('Assigned to me')->toggle()
                    ->query(fn (Builder $query) => $query->where('assigned_to', auth()->id())),
                Filter::make('recent')->label('Updated in the last 7 days')->toggle()
                    ->query(fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('updated_at', '>=', now()->subWeek())
                        ->orWhereHas('activities', fn (Builder $activity) => $activity->where('created_at', '>=', now()->subWeek())))),
                SelectFilter::make('stage')->label('Status')->options(LeadStage::class)->multiple(),
                BusinessProfile::countryFilter(fn () => static::getEloquentQuery()),
                SelectFilter::make('source')->options(LeadSource::class),
                SelectFilter::make('assigned_to')->label('Assigned person')->relationship('assignee', 'name')
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->recordActions([
                LeadActions::call()->iconButton()->tooltip('Start meeting'),
                InteractionActions::noAnswer()->iconButton()->tooltip('No answer'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
                LeadActions::messengerChat()->iconButton()->tooltip('Open Messenger chat'),
            ])
            ->toolbarActions([
                AssignAction::make(),
            ]);
    }

    /** For a tooltip, when the list shows only the start. */
    private static function fullText(?string $text): ?string
    {
        return mb_strlen($text ?? '') > self::LIST_LENGTH ? Str::limit($text, 600) : null;
    }

    /** What the status does not say: why a lead was lost, or that it became a client. */
    private static function outcome(Lead $lead): ?string
    {
        return match (true) {
            filled($lead->lost_reason) => "Lost: {$lead->lost_reason}",
            $lead->isConverted() => 'Converted to client',
            default => null,
        };
    }

    /** Every status on its own colour. @return array<string, string> */
    private static function statusOptions(): array
    {
        return collect(LeadStage::cases())->mapWithKeys(fn (LeadStage $stage) => [
            $stage->value => '<span class="status-option" style="--status-color: var(--'.$stage->getColor().'-'.(in_array($stage, [LeadStage::Negotiation, LeadStage::FollowUpLater], true) ? 800 : 600).')">'.e($stage->getLabel()).'</span>',
        ])->all();
    }

    /** The general notes and the notes of the last meeting, leaving out what is empty. @return array<int, string> */
    private static function noteLines(Lead $lead): array
    {
        $latest = $lead->latestCommunication;

        return array_values(array_filter([
            Str::squish($lead->notes ?? ''),
            $latest ? "{$latest->happened_at->format('d M')}, {$latest->type->getLabel()}: ".Str::squish($latest->description) : null,
        ]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'view' => ViewLead::route('/{record}'),
            'edit' => EditLead::route('/{record}/edit'),
            'call' => CallLead::route('/{record}/call'),
        ];
    }
}
