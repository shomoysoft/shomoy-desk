<?php

namespace App\Filament\Resources\Leads;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Enums\QuestionStatus;
use App\Enums\RequirementStatus;
use App\Filament\Actions\AssignAction;
use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\DocumentRequestsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\ProposalsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\QuestionsRelationManager;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Shared\BusinessProfile;
use App\Filament\Resources\Shared\ContactsRelationManager;
use App\Filament\Resources\Shared\RequirementsRelationManager;
use App\Filament\Resources\Shared\TasksRelationManager;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\Requirement;
use BackedEnum;
use Closure;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use UnitEnum;

class LeadResource extends Resource
{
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

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()->dueForFollowUp()->count() ?: null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'To contact today';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Group::make([
                    Section::make('Business')->columns(2)->schema(LeadFields::business()),
                    Section::make('Primary contact')->description('One way to reach them is enough. Add other people under Contacts on the lead.')->columns(2)->schema(LeadFields::primaryContact()),
                    Section::make('Business understanding')->columns(2)->collapsible()->schema(LeadFields::understanding()),
                    Section::make('Earlier notes')->collapsible()->schema(LeadFields::legacyRequirements())
                        ->description('Written before requirements had their own list, and still used in messages and proposals. Add new requirements on the Discovery tab.')
                        ->visible(fn (?Lead $record) => filled($record?->getOriginal('required_features'))),
                ])->columnSpan(2),
                Section::make('Responsible')->schema([LeadFields::assignee()])->visible(fn () => auth()->user()->isAdmin()),
            ]);
    }

    /** The lead profile: everything about one lead, in tabs. */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Lead')
                    ->contained(false)
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Overview')->icon(Heroicon::OutlinedBuildingOffice2)->columns(['lg' => 3])->schema(static::overview()),
                        BusinessProfile::interactionsTab('Conversation', ViewLead::class),
                        Tab::make('Discovery')->icon(Heroicon::OutlinedLightBulb)
                            ->badge(fn (Lead $record) => $record->questions()->open()->count() ?: null)
                            ->badgeTooltip('Questions still to ask')
                            ->schema([
                                static::understanding(),
                                BusinessProfile::panel(QuestionsRelationManager::class, ViewLead::class),
                                BusinessProfile::panel(RequirementsRelationManager::class, ViewLead::class),
                                static::summary(),
                            ]),
                        Tab::make('Documents')->icon(Heroicon::OutlinedPaperClip)
                            ->badge(fn (Lead $record) => $record->documents()->count() ?: null)
                            ->schema([
                                BusinessProfile::panel(FilesRelationManager::class, ViewLead::class),
                                BusinessProfile::panel(DocumentRequestsRelationManager::class, ViewLead::class),
                            ]),
                        Tab::make('Proposals')->icon(Heroicon::OutlinedDocumentText)
                            ->badge(fn (Lead $record) => $record->proposals()->visibleTo(auth()->user())->count() ?: null)
                            ->visible(fn () => auth()->user()->can('viewAny', Proposal::class))
                            ->schema([BusinessProfile::panel(ProposalsRelationManager::class, ViewLead::class)]),
                    ]),
            ]);
    }

    /** @return array<int, Component> */
    private static function overview(): array
    {
        return [
            Group::make([
                Section::make('Business')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('business_name')->label('Business / company')->placeholder('—')->weight('bold'),
                        TextEntry::make('business_type')->placeholder('—'),
                        TextEntry::make('interest')->label('Interested service')->placeholder('—'),
                        TextEntry::make('website')->placeholder('—')->url(fn (?string $state) => $state, shouldOpenInNewTab: true),
                        TextEntry::make('address')->label('Business location')->placeholder('—')->columnSpanFull(),
                        BusinessProfile::longText('notes', 'General notes'),
                    ]),
                BusinessProfile::recentInteractions(),
            ])->columnSpan(['lg' => 2]),
            Section::make('Status')
                ->schema([
                    TextEntry::make('stage')->label('Lead status')->badge(),
                    TextEntry::make('lost_reason')->visible(fn (Lead $record) => filled($record->lost_reason)),
                    TextEntry::make('nextTask.title')->label('Next task')->weight('bold')->placeholder('Nothing planned')
                        ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                        ->helperText(fn (Lead $record) => $record->nextTask ? implode(' · ', array_filter([
                            ($record->isFollowUpOverdue() ? 'Overdue since ' : 'Due ').$record->nextTask->due_at->format('d M Y'),
                            $record->nextTask->assignee?->name,
                        ])) : null),
                    BusinessProfile::lastCommunication(),
                    TextEntry::make('assignee.name')->label('Assigned person')->placeholder('Nobody'),
                    TextEntry::make('participants.name')->label('Shared with')->badge()->color('gray')
                        ->visible(fn (Lead $record) => $record->participants->isNotEmpty()),
                    TextEntry::make('messenger_url')->label('Messenger')->color('primary')->limit(40)
                        ->visible(fn (?string $state) => filled($state))
                        ->url(fn (?string $state) => $state, shouldOpenInNewTab: true),
                    TextEntry::make('source')->label('Lead source'),
                    TextEntry::make('project.code')->label('Project')->color('primary')
                        ->url(fn (Lead $record) => $record->project && auth()->user()->can('view', $record->project) ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                        ->visible(fn (Lead $record) => $record->isConverted()),
                ]),
            Group::make([
                BusinessProfile::panel(TasksRelationManager::class, ViewLead::class),
                BusinessProfile::panel(ContactsRelationManager::class, ViewLead::class),
            ])->columnSpanFull(),
        ];
    }

    private static function understanding(): Section
    {
        return Section::make('Business understanding')
            ->collapsible()
            ->headerActions([LeadActions::updateBusiness()])
            ->columns(2)
            ->schema([
                ...static::answers(array_diff(array_keys(Lead::REQUIREMENTS), Lead::LEGACY, Lead::TEAM_NOTES, ['budget', 'deadline'])),
                TextEntry::make('budget')->placeholder('—'),
                TextEntry::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('—'),
                ...static::answers(Lead::TEAM_NOTES),
            ]);
    }

    /** What we found out so far. Everything here comes from the requirements, questions and business understanding above it. */
    private static function summary(): Section
    {
        return Section::make('Requirements summary')
            ->description('A read-only overview of the requirements and questions above. To add something, use the Requirements list.')
            ->collapsible()
            ->schema([
                static::requirementTitles('confirmed', 'Confirmed requirements', fn (Builder $query) => $query->confirmed()),
                static::requirementTitles('proposed', 'Proposed requirements', fn (Builder $query) => $query->where('status', RequirementStatus::New)),
                static::requirementTitles('pending_clarification', 'Requirements pending clarification', fn (Builder $query) => $query->where('status', RequirementStatus::PendingClarification)),
                TextEntry::make('requirement_categories')->label('Categories')->badge()->color('gray')
                    ->state(fn (Lead $record) => static::categories($record))
                    ->visible(fn (Lead $record) => static::categories($record) !== []),
                // Named differently, because Business understanding shows the same field.
                BusinessProfile::longText('summary_business_rules', Lead::REQUIREMENTS['business_rules'])
                    ->state(fn (Lead $record) => $record->business_rules),
                TextEntry::make('to_clarify')->label('Questions needing clarification')->placeholder('Nothing to clarify')->bulleted()->color('warning')
                    ->state(fn (Lead $record) => $record->openQuestionLines(QuestionStatus::NeedsClarification)),
                TextEntry::make('still_to_ask')->label('Unanswered questions')->placeholder('No unanswered questions')->bulleted()
                    ->state(fn (Lead $record) => $record->openQuestionLines(QuestionStatus::NotAsked)),
                BusinessProfile::longText('required_features', 'Earlier notes: features they asked for')
                    ->helperText('Written before requirements had their own list. You can correct this text on the edit page of the lead.')
                    ->visible(fn (Lead $record) => filled($record->required_features)),
            ]);
    }

    /** Titles that open the requirement they come from. */
    private static function requirementTitles(string $name, string $label, Closure $filter): TextEntry
    {
        return TextEntry::make($name)->label($label)->placeholder('None yet')->bulleted()
            ->state(fn (Lead $record) => $record->requirements()->tap($filter)->oldest('id')->get()->all())
            ->formatStateUsing(fn (Requirement $state) => auth()->user()->can('update', $state)
                ? new HtmlString(Blade::render(
                    '<x-filament::link tag="button" icon="heroicon-m-pencil-square" icon-position="after" tooltip="Edit requirement" x-on:click="$dispatch(\'open-requirement\', { requirement: {{ $id }} })">{{ $title }}</x-filament::link>',
                    ['id' => $state->id, 'title' => $state->title],
                ))
                : $state->title);
    }

    /** @return array<int, string> */
    private static function categories(Lead $lead): array
    {
        return $lead->requirements()->where('status', '!=', RequirementStatus::Rejected)->whereNotNull('category')
            ->distinct()->orderBy('category')->pluck('category')->all();
    }

    /** @param  array<int, string>  $fields @return array<int, TextEntry> */
    private static function answers(array $fields): array
    {
        return array_map(fn (string $field) => BusinessProfile::longText($field, Lead::REQUIREMENTS[$field]), array_values($fields));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['assignee', 'participants', 'latestCommunication'])
                ->withNextTask()
                ->withMax(['activities as last_contact_at' => fn (Builder $q) => $q->held()->whereIn('type', ActivityType::contacts())], 'happened_at'))
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('next_task_at IS NULL')->orderBy('next_task_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('name')->label('Lead')->searchable(['name', 'business_name'])->sortable()->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->searchable(['phone', 'whatsapp'])->placeholder('—'),
                TextColumn::make('interest')->label('Service')->placeholder('—')->searchable()->wrap()->toggleable(),
                TextColumn::make('stage')->label('Status')->badge(),
                TextColumn::make('client_notes')->label('Notes')->placeholder('No notes')->wrap()->toggleable()
                    ->state(fn (Lead $record) => Str::limit(static::noteLines($record)[0] ?? '', 90) ?: null)
                    ->description(fn (Lead $record) => Str::limit(static::noteLines($record)[1] ?? '', 90) ?: null)
                    ->tooltip(fn (Lead $record) => Str::limit(implode(' | ', static::noteLines($record)), 600) ?: null),
                TextColumn::make('next_task_at')->label('Next task')->date('d M Y')->placeholder('—')->sortable()
                    ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                    ->description(fn (Lead $record) => $record->nextTask
                        ? ($record->isFollowUpOverdue() ? 'Overdue: ' : '').Str::limit($record->nextTask->title, 28)
                        : null),
                TextColumn::make('last_contact_at')->label('Last contact')->placeholder('Never')->sortable()->toggleable()
                    ->formatStateUsing(fn (string $state) => Carbon::parse($state)->diffForHumans()),
                TextColumn::make('source')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('Nobody')->toggleable(),
                TextColumn::make('created_at')->label('Added')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('mine')->label('Assigned to me')->toggle()
                    ->query(fn (Builder $query) => $query->where('assigned_to', auth()->id())),
                Filter::make('overdue')->label('Overdue task')->toggle()
                    ->query(fn (Builder $query) => $query->open()->whereHas('tasks', fn (Builder $q) => $q->overdue())),
                Filter::make('recent')->label('Updated in the last 7 days')->toggle()
                    ->query(fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('updated_at', '>=', now()->subWeek())
                        ->orWhereHas('activities', fn (Builder $activity) => $activity->where('created_at', '>=', now()->subWeek())))),
                SelectFilter::make('stage')->label('Status')->options(LeadStage::class)->multiple(),
                SelectFilter::make('source')->options(LeadSource::class),
                SelectFilter::make('assigned_to')->label('Assigned person')->relationship('assignee', 'name')
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->recordActions([
                InteractionActions::add()->iconButton()->tooltip('Add interaction'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
                LeadActions::messengerChat()->iconButton()->tooltip('Open Messenger chat'),
            ])
            ->toolbarActions([
                AssignAction::make(),
            ]);
    }

    /** The general notes and what was written after the last conversation, leaving out what is empty. @return array<int, string> */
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
        ];
    }
}
