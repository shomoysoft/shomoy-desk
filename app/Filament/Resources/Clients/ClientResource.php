<?php

namespace App\Filament\Resources\Clients;

use App\Enums\ClientStatus;
use App\Filament\Actions\AssignAction;
use App\Filament\Actions\InteractionActions;
use App\Filament\Forms\LeadFields;
use App\Filament\Forms\ReachFields;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Clients\RelationManagers\ProjectsRelationManager;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Resources\Shared\BusinessProfile;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use App\Models\Client;
use App\Models\Lead;
use App\Support\Country;
use App\Support\PhoneNumber;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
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
use Illuminate\Support\Collection;
use UnitEnum;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'company_name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['company_name', 'contact_person', 'phone', 'email', 'contacts.name', 'contacts.phone'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter(['Contact' => $record->contact_person, 'Phone' => $record->phone]);
    }

    public static function getGlobalSearchResults(string $search): Collection
    {
        return parent::getGlobalSearchResults(PhoneNumber::searchTerm($search));
    }

    /** Form fields, also reused for "create client" inside the project form. */
    public static function formFields(): array
    {
        return [...static::businessFields(), ...static::contactFields()];
    }

    /** @return array<int, Component> */
    private static function businessFields(): array
    {
        return [
            TextInput::make('company_name')->label('Company / client name')->required()->maxLength(255),
            TextInput::make('business_type')->placeholder('e.g. Metal sheet cutting')->maxLength(255),
            TextInput::make('website')->url()->placeholder('https://')->maxLength(255)->columnSpanFull(),
            Textarea::make('address')->rows(2)->maxLength(500)->columnSpanFull(),
            Textarea::make('notes')->rows(3)->columnSpanFull(),
        ];
    }

    /** The primary contact; everyone else is added under Contacts. @return array<int, Component> */
    private static function contactFields(): array
    {
        return [
            TextInput::make('contact_person')->maxLength(255),
            TextInput::make('designation')->placeholder('e.g. Managing Director')->maxLength(255),
            ReachFields::country(),
            ReachFields::number('phone'),
            ReachFields::email(),
            ReachFields::known(),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Business')->columns(2)->schema([
                ...static::businessFields(),
                Select::make('status')->options(ClientStatus::class)->default(ClientStatus::Active)->required()->native(false),
                LeadFields::assignee()->helperText('Employees see only the clients assigned to them.'),
            ])->columnSpanFull(),
            Section::make('Primary contact')->description('Add other people under Contacts on the client.')->columns(2)
                ->schema(static::contactFields())->columnSpanFull(),
        ]);
    }

    /** The client profile: everything about one client, in tabs. */
    public static function infolist(Schema $schema): Schema
    {
        $tab = fn (string $label, Heroicon $icon, string $manager) => Tab::make($label)->icon($icon)
            ->visible(fn (Client $record) => $manager::canViewForRecord($record, ViewClient::class))
            ->schema([BusinessProfile::panel($manager, ViewClient::class)]);

        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Client')
                    ->contained(false)
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Overview')->icon(Heroicon::OutlinedBuildingOffice2)->columns(['lg' => 3])->schema(static::overview()),
                        ...BusinessProfile::tabs(ViewClient::class),
                        $tab('Documents', Heroicon::OutlinedPaperClip, DocumentsRelationManager::class)
                            ->badge(fn (Client $record) => DocumentsRelationManager::getBadge($record, ViewClient::class)),
                        $tab('Projects', Heroicon::OutlinedBriefcase, ProjectsRelationManager::class),
                        $tab('Payment history', Heroicon::OutlinedBanknotes, PaymentsRelationManager::class),
                        $tab('Timeline', Heroicon::OutlinedClock, ActivitiesRelationManager::class),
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
                        TextEntry::make('company_name')->label('Company / client name')->weight('bold'),
                        TextEntry::make('business_type')->placeholder('—'),
                        TextEntry::make('website')->placeholder('—')->url(fn ($state) => $state, shouldOpenInNewTab: true),
                        TextEntry::make('country')->placeholder('—')->formatStateUsing(fn (string $state) => Country::name($state)),
                        TextEntry::make('address')->placeholder('—'),
                        TextEntry::make('notes')->placeholder('—')->columnSpanFull()->prose(),
                    ]),
                BusinessProfile::primaryContact(),
                BusinessProfile::recentInteractions(),
                BusinessProfile::unansweredCalls(),
                static::firstConversations(),
            ])->columnSpan(['lg' => 2]),
            Group::make([
                Section::make('Status')->schema([
                    TextEntry::make('status')->label('Client status')->badge(),
                    ...BusinessProfile::relationship(),
                    TextEntry::make('created_at')->label('Client since')->date('d M Y'),
                ]),
                Section::make('Account')
                    ->visible(fn () => ProjectResource::canAccess() || auth()->user()->canSeeMoney())
                    ->schema([
                        Grid::make(2)->visible(fn () => ProjectResource::canAccess())->schema([
                            TextEntry::make('projects_count')->label('Projects')
                                ->state(fn (Client $record) => (int) $record->projectTotals?->projects_count),
                            TextEntry::make('active_count')->label('Active')
                                ->state(fn (Client $record) => (int) $record->projectTotals?->active_count),
                        ]),
                        TextEntry::make('value')->label('Total project value')->visible(fn () => auth()->user()->canSeeMoney())
                            ->state(fn (Client $record) => taka((float) $record->projectTotals?->value_sum)),
                        TextEntry::make('received')->visible(fn () => auth()->user()->canSeeMoney())->label('Received')->color('success')
                            ->state(fn (Client $record) => taka((float) $record->projectTotals?->received_sum)),
                        TextEntry::make('outstanding')->visible(fn () => auth()->user()->canSeeMoney())->label('Outstanding')->weight('bold')
                            ->state(fn (Client $record) => taka((float) $record->projectTotals?->outstanding_sum))
                            ->color(fn (Client $record) => $record->projectTotals?->outstanding_sum > 0 ? 'danger' : 'success'),
                    ]),
            ]),
        ];
    }

    /** What was written down while the client was still a lead, for people who can open that lead. */
    private static function firstConversations(): Section
    {
        $leads = fn (Client $record) => auth()->user()->can('viewAny', Lead::class)
            ? $record->leads()->visibleTo(auth()->user())->oldest('id')->get()
            : collect();
        $summary = fn (Client $record) => $leads($record)
            ->map(fn (Lead $lead) => $lead->requirementsSummary(withItems: false))->filter()->implode("\n\n");

        return Section::make('From the lead')
            ->collapsible()
            ->visible(fn (Client $record) => $leads($record)->isNotEmpty() || $record->requirements()->exists())
            ->schema([
                BusinessProfile::earlierRequirements(),
                BusinessProfile::longText('lead_requirements', 'Business requirements')->state($summary)
                    ->visible(fn (Client $record) => filled($summary($record))),
                RepeatableEntry::make('from_leads')->label('More is on the lead')->contained(false)
                    ->visible(fn (Client $record) => $leads($record)->isNotEmpty())
                    ->state($leads)
                    ->schema([
                        TextEntry::make('name')->hiddenLabel()->color('primary')->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                            ->formatStateUsing(fn (Lead $record) => $record->label())
                            ->url(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record])),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('assignee')
                ->withUnansweredCalls()
                ->withCount('projects')
                ->withSum(['projects as total_value' => fn (Builder $q) => $q->where('status', '!=', 'cancelled')], 'total_value')
                ->withSum('projects as total_received', 'amount_received'))
            ->defaultSort(fn (Builder $query, ListClients $livewire) => $livewire->activeTab === 'not_answering'
                ? $query->orderByDesc('open_unanswered_calls_count')->orderBy('company_name')
                : $query->orderBy('company_name'))
            ->columns([
                TextColumn::make('company_name')
                    ->label('Client')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->wrap()
                    ->description(fn (Client $record) => $record->contact_person),
                TextColumn::make('status')->badge(),
                TextColumn::make('business_type')->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')->label('Phone and email')->searchable(['phone', 'email'])->placeholder('—')
                    ->state(fn (Client $record) => $record->phone ?: $record->email)
                    ->description(fn (Client $record) => $record->phone ? $record->email : null),
                BusinessProfile::unansweredCallsColumn(),
                TextColumn::make('country')->formatStateUsing(fn (string $state) => Country::name($state))->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('projects_count')->label('Projects')->sortable()->alignCenter()
                    ->visible(fn () => ProjectResource::canAccess()),
                TextColumn::make('total_value')->label('Value')->numeric(0)->prefix('৳')->sortable()
                    ->visible(fn () => auth()->user()->canSeeMoney()),
                TextColumn::make('total_received')->label('Received')->numeric(0)->prefix('৳')->sortable()->color('success')
                    ->visible(fn () => auth()->user()->canSeeMoney()),
                TextColumn::make('due')->label('Outstanding')
                    ->visible(fn () => auth()->user()->canSeeMoney())
                    ->state(fn (Client $record) => max(0, (float) $record->total_value - (float) $record->total_received))
                    ->numeric(0)->prefix('৳')
                    ->color(fn ($state) => $state > 0 ? 'danger' : 'gray'),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('Nobody')->wrap()->toggleable()
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->filters([
                SelectFilter::make('status')->options(ClientStatus::class),
                BusinessProfile::countryFilter(fn () => static::getEloquentQuery()),
                SelectFilter::make('assigned_to')->label('Assigned person')->relationship('assignee', 'name')
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->recordActions([
                InteractionActions::noAnswer()->iconButton()->tooltip('No answer'),
                ViewAction::make()->iconButton()->tooltip('View'),
                EditAction::make()->iconButton()->tooltip('Edit'),
            ])
            ->toolbarActions([
                AssignAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            'view' => ViewClient::route('/{record}'),
            'edit' => EditClient::route('/{record}/edit'),
        ];
    }
}
