<?php

namespace App\Filament\Resources\Leads;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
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
use BackedEnum;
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
                    Section::make('Requirements summary')->collapsible()->schema(LeadFields::requirements()),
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
                ...static::answers(array_diff(array_keys(Lead::REQUIREMENTS), Lead::SUMMARY, ['budget', 'deadline'])),
                TextEntry::make('budget')->placeholder('—'),
                TextEntry::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('—'),
            ]);
    }

    /** What to build and what is still unknown. Confirmed points and open questions come from the lists above it. */
    private static function summary(): Section
    {
        return Section::make('Requirements summary')
            ->collapsible()
            ->headerActions([LeadActions::updateRequirements()])
            ->schema([
                ...static::answers(['required_features', 'business_rules']),
                TextEntry::make('confirmed')->label('Confirmed requirements')->placeholder('Nothing confirmed yet')->bulleted()
                    ->state(fn (Lead $record) => $record->requirements()->confirmed()->oldest('id')->pluck('title')->all()),
                TextEntry::make('still_to_ask')->placeholder('No open questions')->bulleted()->color('warning')
                    ->state(fn (Lead $record) => $record->openQuestionLines()),
                ...static::answers(['technical_notes', 'observations']),
            ]);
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
                ->with(['assignee', 'participants'])
                ->withNextTask()
                ->withMax(['activities as last_contact_at' => fn (Builder $q) => $q->held()->whereIn('type', ActivityType::contacts())], 'happened_at'))
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('next_task_at IS NULL')->orderBy('next_task_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('name')->label('Lead')->searchable(['name', 'business_name'])->sortable()->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->searchable(['phone', 'whatsapp'])->placeholder('—'),
                TextColumn::make('interest')->label('Service')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stage')->label('Status')->badge(),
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

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'view' => ViewLead::route('/{record}'),
            'edit' => EditLead::route('/{record}/edit'),
        ];
    }
}
