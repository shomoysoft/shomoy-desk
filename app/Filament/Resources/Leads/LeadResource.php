<?php

namespace App\Filament\Resources\Leads;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Filament\Actions\AssignAction;
use App\Filament\Actions\LeadActions;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\CommunicationsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\DocumentRequestsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\ProposalsRelationManager;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Lead;
use App\Models\Proposal;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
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
        return ['name', 'business_name', 'phone', 'whatsapp', 'email'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->label();
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Phone' => $record->phone, 'Status' => $record->stage->getLabel()];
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
                    Section::make('Lead')->columns(2)->schema(LeadFields::profile()),
                    Section::make('Requirements')->columns(2)->collapsible()->schema(LeadFields::requirements()),
                ])->columnSpan(2),
                Section::make('Follow-up')->schema([
                    LeadFields::followUp(),
                    LeadFields::assignee(),
                ]),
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
                        Tab::make('Overview')->icon(Heroicon::OutlinedUser)->columns(3)->schema(static::overview()),
                        Tab::make('Communications')->icon(Heroicon::OutlinedChatBubbleLeftRight)
                            ->badge(fn (Lead $record) => $record->communications()->count() ?: null)
                            ->schema([static::panel(CommunicationsRelationManager::class)]),
                        Tab::make('Requirements')->icon(Heroicon::OutlinedClipboardDocumentList)->schema([static::requirements()]),
                        Tab::make('Documents')->icon(Heroicon::OutlinedPaperClip)
                            ->badge(fn (Lead $record) => $record->documents()->count() ?: null)
                            ->schema([
                                static::panel(FilesRelationManager::class),
                                static::panel(DocumentRequestsRelationManager::class),
                            ]),
                        Tab::make('Proposals')->icon(Heroicon::OutlinedDocumentText)
                            ->badge(fn (Lead $record) => $record->proposals()->visibleTo(auth()->user())->count() ?: null)
                            ->visible(fn () => auth()->user()->can('viewAny', Proposal::class))
                            ->schema([static::panel(ProposalsRelationManager::class)]),
                    ]),
            ]);
    }

    /** @return array<int, Section> */
    private static function overview(): array
    {
        return [
            Section::make('Contact')
                ->columnSpan(2)
                ->columns(2)
                ->schema([
                    TextEntry::make('name')->label('Contact person')->weight('bold'),
                    TextEntry::make('business_name')->label('Business / company')->placeholder('—')->weight('bold'),
                    TextEntry::make('phone')->copyable()->url(fn (string $state) => "tel:{$state}"),
                    TextEntry::make('whatsapp')->label('WhatsApp')
                        ->state(fn (Lead $record) => $record->whatsapp ?: $record->phone)
                        ->color('primary')
                        ->url(fn (Lead $record) => $record->whatsappUrl(), shouldOpenInNewTab: true),
                    TextEntry::make('email')->copyable()->placeholder('—'),
                    TextEntry::make('business_type')->placeholder('—'),
                    TextEntry::make('address')->label('Business location')->placeholder('—'),
                    TextEntry::make('interest')->label('Interested service')->placeholder('—'),
                    static::longText('notes', 'General notes'),
                ]),
            Section::make('Status')
                ->schema([
                    TextEntry::make('stage')->label('Lead status')->badge(),
                    TextEntry::make('lost_reason')->visible(fn (Lead $record) => filled($record->lost_reason)),
                    TextEntry::make('next_follow_up_date')->label('Follow-up date')->date('d M Y')->placeholder('Not set')->weight('bold')
                        ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                        ->visible(fn (Lead $record) => $record->stage->isOpen()),
                    TextEntry::make('next_action')
                        ->state(fn (Lead $record) => $record->communications()->latest('happened_at')->latest('id')->value('next_action'))
                        ->visible(fn (?string $state) => filled($state)),
                    TextEntry::make('source')->label('Lead source'),
                    TextEntry::make('assignee.name')->label('Assigned person')->placeholder('—'),
                    TextEntry::make('project.code')->label('Project')->color('primary')
                        ->url(fn (Lead $record) => $record->project && auth()->user()->can('view', $record->project) ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                        ->visible(fn (Lead $record) => $record->isConverted()),
                ]),
        ];
    }

    private static function requirements(): Section
    {
        return Section::make('Business requirements')
            ->headerActions([LeadActions::updateRequirements()])
            ->columns(2)
            ->schema([
                ...collect(Lead::REQUIREMENTS)->except(['budget', 'deadline', 'observations'])
                    ->map(fn (string $label, string $field) => static::longText($field, $label))
                    ->values()->all(),
                TextEntry::make('budget')->placeholder('—'),
                TextEntry::make('deadline')->label(Lead::REQUIREMENTS['deadline'])->placeholder('—'),
                static::longText('observations', Lead::REQUIREMENTS['observations']),
            ]);
    }

    /** A relation manager as the content of a tab. */
    private static function panel(string $manager): Livewire
    {
        return Livewire::make($manager, fn (Lead $record) => ['ownerRecord' => $record, 'pageClass' => ViewLead::class])->key($manager);
    }

    private static function longText(string $field, string $label): TextEntry
    {
        return TextEntry::make($field)->label($label)->placeholder('—')->columnSpanFull()
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('assignee')
                ->withMax(['activities as last_contact_at' => fn (Builder $q) => $q->whereIn('type', ActivityType::contacts())], 'happened_at'))
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('next_follow_up_date IS NULL')->orderBy('next_follow_up_date')->orderByDesc('id'))
            ->columns([
                TextColumn::make('name')->label('Lead')->searchable(['name', 'business_name'])->sortable()->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->searchable(['phone', 'whatsapp']),
                TextColumn::make('interest')->label('Service')->placeholder('—')->toggleable(),
                TextColumn::make('stage')->label('Status')->badge(),
                TextColumn::make('next_follow_up_date')->label('Follow-up')->date('d M Y')->placeholder('—')->sortable()
                    ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                    ->description(fn (Lead $record) => $record->isFollowUpOverdue() ? 'Overdue' : null),
                TextColumn::make('last_contact_at')->label('Last contact')->placeholder('Never')->toggleable()
                    ->formatStateUsing(fn (string $state) => Carbon::parse($state)->diffForHumans()),
                TextColumn::make('source')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('Nobody')->toggleable()
                    ->visible(fn () => auth()->user()->isAdmin()),
                TextColumn::make('created_at')->label('Added')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('stage')->label('Status')->options(LeadStage::class)->multiple(),
                SelectFilter::make('source')->options(LeadSource::class),
                SelectFilter::make('assigned_to')->label('Assigned person')->relationship('assignee', 'name')
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->recordActions([
                LeadActions::addCommunication()->iconButton()->tooltip('Add communication'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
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
