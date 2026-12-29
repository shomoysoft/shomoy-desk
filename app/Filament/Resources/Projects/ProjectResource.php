<?php

namespace App\Filament\Resources\Projects;

use App\Enums\ProjectStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Projects\Pages\CreateProject;
use App\Filament\Resources\Projects\Pages\EditProject;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Projects\RelationManagers\PaymentRequestsRelationManager;
use App\Filament\Resources\Projects\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Projects\RelationManagers\ProposalsRelationManager;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use App\Models\Project;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|UnitEnum|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'name', 'client.company_name'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->label();
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Client' => $record->client->company_name, 'Status' => $record->status->getLabel()];
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()->whereIn('status', ProjectStatus::active())->count() ?: null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Active projects';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Group::make([
                    Section::make('Project')
                        ->columns(2)
                        ->schema([
                            Select::make('client_id')
                                ->label('Client')
                                ->relationship('client', 'company_name', fn (Builder $query, ?Project $record) => $query
                                    ->where(fn (Builder $q) => $q->visibleTo(auth()->user())->orWhere('clients.id', $record?->client_id)))
                                ->searchable()
                                ->preload()
                                ->required()
                                ->default(fn () => request()->integer('client_id') ?: null)
                                ->createOptionForm(ClientResource::formFields())
                                ->createOptionAction(fn (Action $action) => $action->authorize(fn () => ClientResource::canCreate()))
                                ->createOptionModalHeading('New client')
                                ->columnSpanFull(),
                            TextInput::make('name')
                                ->label('Project name')
                                ->required()
                                ->maxLength(255)
                                ->placeholder('e.g. Travel Agency Website & Management System')
                                ->columnSpanFull(),
                            TextInput::make('type')->datalist(Project::TYPES)->placeholder('Website, Software…')->maxLength(255),
                            TextInput::make('total_value')->label('Total project value')->numeric()->prefix('৳')->minValue(0)->default(0)->required()
                                ->visible(fn () => auth()->user()->canSeeMoney()),
                            Textarea::make('description')->rows(3)->columnSpanFull()->placeholder('Short summary of the scope'),
                        ]),
                    Section::make('Internal notes')
                        ->collapsible()
                        ->schema([Textarea::make('notes')->hiddenLabel()->rows(4)]),
                ])->columnSpan(2),

                Group::make([
                    Section::make('Status & schedule')
                        ->schema([
                            TextEntry::make('code')->label('Project ID')->weight('bold')->copyable()->visibleOn('edit'),
                            Select::make('status')->options(ProjectStatus::class)->default(ProjectStatus::Lead)->required()->native(false),
                            DatePicker::make('start_date')->native(false)->displayFormat('d M Y'),
                            DatePicker::make('expected_delivery_date')->label('Expected delivery')->native(false)->displayFormat('d M Y')
                                ->afterOrEqual('start_date'),
                            DatePicker::make('completed_date')->native(false)->displayFormat('d M Y')->visibleOn('edit'),
                        ]),
                    Section::make('Team')
                        ->schema([
                            Select::make('assigned_to')->label('Assigned to')->relationship('assignee', 'name')->searchable()->preload()
                                ->helperText('Employees see the projects assigned to them, and those of their own clients.')
                                ->visible(fn () => auth()->user()->isAdmin()),
                            TextInput::make('team')->placeholder('e.g. Rakib (dev), Sumi (design)')->maxLength(255),
                        ]),
                ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make(fn (Project $record) => $record->name)
                    ->description(fn (Project $record) => $record->description)
                    ->columnSpan(2)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('code')->label('Project ID')->weight('bold')->copyable(),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('type')->placeholder('—'),
                        TextEntry::make('client.company_name')->label('Client')
                            ->url(fn (Project $record) => auth()->user()->can('view', $record->client) ? ClientResource::getUrl('view', ['record' => $record->client_id]) : null)
                            ->color('primary'),
                        TextEntry::make('client.contact_person')->label('Contact person')->placeholder('—')
                            ->visible(fn (Project $record) => auth()->user()->can('view', $record->client))
                            ->helperText(fn (Project $record) => $record->client->phone),
                        TextEntry::make('assignee.name')->label('Assigned to')->placeholder('—')
                            ->helperText(fn (Project $record) => $record->team),
                        TextEntry::make('start_date')->date('d M Y')->placeholder('—'),
                        TextEntry::make('expected_delivery_date')->label('Expected delivery')->date('d M Y')->placeholder('—')
                            ->color(fn (Project $record) => $record->expected_delivery_date?->isPast()
                                && ! in_array($record->status, [ProjectStatus::Completed, ProjectStatus::Cancelled], true) ? 'danger' : null),
                        TextEntry::make('completed_date')->date('d M Y')->placeholder('—'),
                        TextEntry::make('notes')->label('Internal notes')->placeholder('—')->columnSpanFull()
                            ->visible(fn (Project $record) => filled($record->notes)),
                    ]),
                Section::make('Finance')
                    ->visible(fn () => auth()->user()->canSeeMoney())
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->schema([
                        TextEntry::make('total_value')->label('Total project value')->size('lg')->weight('bold')
                            ->formatStateUsing(fn ($state) => taka($state)),
                        Grid::make(2)->schema([
                            TextEntry::make('amount_received')->label('Received')->color('success')->weight('bold')
                                ->formatStateUsing(fn ($state) => taka($state)),
                            TextEntry::make('outstanding')->label('Outstanding')->weight('bold')
                                ->state(fn (Project $record) => $record->outstanding())
                                ->formatStateUsing(fn ($state) => taka($state))
                                ->color(fn ($state) => $state > 0 ? 'danger' : 'success'),
                        ]),
                        TextEntry::make('progress')->label('Collected')
                            ->state(fn (Project $record) => (float) $record->total_value > 0
                                ? round((float) $record->amount_received / (float) $record->total_value * 100).'%'
                                : '—'),
                        TextEntry::make('overdue')->label('Overdue')->color('danger')->weight('bold')
                            ->state(fn (Project $record) => $record->overdueAmount())
                            ->formatStateUsing(fn ($state) => taka($state))
                            ->visible(fn (Project $record) => $record->overdueAmount() > 0),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['client', 'assignee']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('code')->label('ID')->searchable()->sortable()->weight('bold'),
                TextColumn::make('name')
                    ->label('Project')
                    ->searchable()
                    ->wrap()
                    ->description(fn (Project $record) => $record->client->company_name),
                TextColumn::make('client.company_name')->label('Client')->searchable()->hidden(),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('total_value')->visible(fn () => auth()->user()->canSeeMoney())
                    ->label('Value')->numeric(0)->prefix('৳')->sortable()
                    ->summarize(Sum::make()->label('')->numeric(0)->prefix('৳')),
                TextColumn::make('amount_received')->visible(fn () => auth()->user()->canSeeMoney())
                    ->label('Received')->numeric(0)->prefix('৳')->sortable()->color('success')
                    ->summarize(Sum::make()->label('')->numeric(0)->prefix('৳')),
                TextColumn::make('outstanding')
                    ->visible(fn () => auth()->user()->canSeeMoney())
                    ->state(fn (Project $record) => $record->outstanding())
                    ->numeric(0)->prefix('৳')
                    ->color(fn ($state) => $state > 0 ? 'danger' : 'gray'),
                TextColumn::make('expected_delivery_date')->label('Delivery')->date('d M Y')->sortable()->toggleable()
                    ->color(fn (Project $record) => $record->expected_delivery_date?->isPast()
                        && ! in_array($record->status, [ProjectStatus::Completed, ProjectStatus::Cancelled], true) ? 'danger' : null),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('type')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(ProjectStatus::class)->multiple(),
                SelectFilter::make('client_id')->label('Client')->relationship('client', 'company_name', fn (Builder $query) => $query->visibleTo(auth()->user()))->searchable()->preload(),
                SelectFilter::make('assigned_to')->label('Assigned to')->relationship('assignee', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            PaymentRequestsRelationManager::class,
            PaymentsRelationManager::class,
            ProposalsRelationManager::class,
            DocumentsRelationManager::class,
            ActivitiesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProjects::route('/'),
            'create' => CreateProject::route('/create'),
            'view' => ViewProject::route('/{record}'),
            'edit' => EditProject::route('/{record}/edit'),
        ];
    }
}
