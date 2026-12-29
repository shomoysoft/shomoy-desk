<?php

namespace App\Filament\Resources\Clients;

use App\Enums\ProjectStatus;
use App\Filament\Actions\AssignAction;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Clients\RelationManagers\ProjectsRelationManager;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use App\Models\Client;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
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
        return ['company_name', 'contact_person', 'phone', 'email'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter(['Contact' => $record->contact_person, 'Phone' => $record->phone]);
    }

    /** Form fields, also reused for "create client" inside the project form. */
    public static function formFields(): array
    {
        return [
            TextInput::make('company_name')->label('Company / client name')->required()->maxLength(255),
            TextInput::make('contact_person')->maxLength(255),
            TextInput::make('designation')->placeholder('e.g. Managing Director')->maxLength(255),
            TextInput::make('phone')->tel()->maxLength(30),
            TextInput::make('email')->email()->maxLength(255),
            TextInput::make('website')->url()->placeholder('https://')->maxLength(255),
            Textarea::make('address')->rows(2)->maxLength(500)->columnSpanFull(),
            Textarea::make('notes')->rows(3)->columnSpanFull(),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Client details')->columns(2)->schema([
                ...static::formFields(),
                LeadFields::assignee()->helperText('Employees see only the clients assigned to them.'),
            ])->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Client')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('company_name')->weight('bold')->size('lg')->columnSpanFull(),
                        TextEntry::make('contact_person')->placeholder('—')
                            ->formatStateUsing(fn (Client $record, $state) => $state.($record->designation ? ", {$record->designation}" : '')),
                        TextEntry::make('phone')->placeholder('—')->copyable()->url(fn ($state) => $state ? "tel:{$state}" : null),
                        TextEntry::make('email')->placeholder('—')->copyable()->url(fn ($state) => $state ? "mailto:{$state}" : null),
                        TextEntry::make('website')->placeholder('—')->url(fn ($state) => $state, shouldOpenInNewTab: true),
                        TextEntry::make('address')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('notes')->placeholder('—')->columnSpanFull()->prose(),
                    ]),
                Section::make('Account')
                    ->schema([
                        Grid::make(2)->visible(fn () => ProjectResource::canAccess())->schema([
                            TextEntry::make('projects_count')->label('Projects')
                                ->state(fn (Client $record) => $record->projects()->count()),
                            TextEntry::make('active_count')->label('Active')
                                ->state(fn (Client $record) => $record->projects()->whereIn('status', ProjectStatus::active())->count()),
                        ]),
                        TextEntry::make('value')->label('Total project value')->visible(fn () => auth()->user()->canSeeMoney())
                            ->state(fn (Client $record) => taka($record->projects()->where('status', '!=', 'cancelled')->sum('total_value'))),
                        TextEntry::make('received')->visible(fn () => auth()->user()->canSeeMoney())->label('Received')->color('success')
                            ->state(fn (Client $record) => taka($record->projects()->sum('amount_received'))),
                        TextEntry::make('outstanding')->visible(fn () => auth()->user()->canSeeMoney())->label('Outstanding')->weight('bold')
                            ->state(fn (Client $record) => taka(static::outstanding($record)))
                            ->color(fn (Client $record) => static::outstanding($record) > 0 ? 'danger' : 'success'),
                        TextEntry::make('assignee.name')->label('Assigned person')->placeholder('Nobody'),
                        TextEntry::make('created_at')->label('Client since')->date('d M Y'),
                    ]),
            ]);
    }

    public static function outstanding(Client $client): float
    {
        return (float) $client->projects()
            ->where('status', '!=', 'cancelled')
            ->selectRaw('COALESCE(SUM(CASE WHEN total_value > amount_received THEN total_value - amount_received ELSE 0 END), 0) as due')
            ->value('due');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('assignee')
                ->withCount('projects')
                ->withSum(['projects as total_value' => fn (Builder $q) => $q->where('status', '!=', 'cancelled')], 'total_value')
                ->withSum('projects as total_received', 'amount_received'))
            ->defaultSort('company_name')
            ->columns([
                TextColumn::make('company_name')
                    ->label('Client')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (Client $record) => $record->contact_person),
                TextColumn::make('phone')->searchable()->placeholder('—'),
                TextColumn::make('email')->searchable()->placeholder('—')->toggleable(),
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
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('Nobody')->toggleable()
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->filters([
                SelectFilter::make('assigned_to')->label('Assigned person')->relationship('assignee', 'name')
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                AssignAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ProjectsRelationManager::class,
            PaymentsRelationManager::class,
            DocumentsRelationManager::class,
            ActivitiesRelationManager::class,
        ];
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
