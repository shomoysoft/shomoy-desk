<?php

namespace App\Filament\Resources\Leads;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Filament\Actions\LeadActions;
use App\Filament\Forms\LeadFields;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\DocumentRequestsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Models\Lead;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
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
        return ['name', 'business_name', 'phone'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->label();
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Phone' => $record->phone, 'Stage' => $record->stage->getLabel()];
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) Lead::query()->dueForFollowUp()->count() ?: null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'To call today';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Group::make(LeadFields::questions())->columnSpan(2),
                Group::make([
                    Section::make('Contact')->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('phone')->label('Phone / WhatsApp')->tel()->required()->maxLength(30),
                        TextInput::make('email')->email()->maxLength(255),
                        Textarea::make('address')->rows(2)->maxLength(500),
                        Select::make('source')->options(LeadSource::class)->required()->native(false),
                    ]),
                    Section::make('Follow-up')->schema([
                        LeadFields::followUp(),
                        Select::make('assigned_to')->label('Assigned to')->relationship('assignee', 'name')->searchable()->preload(),
                        Textarea::make('notes')->label('Internal notes')->rows(4)->maxLength(10000),
                    ]),
                ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Requirements')
                    ->columnSpan(2)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('business_name')->label('Business')->placeholder('—')->weight('bold'),
                        TextEntry::make('business_type')->placeholder('—'),
                        TextEntry::make('interest')->label('Interested in')->placeholder('—'),
                        TextEntry::make('branches')->placeholder('—'),
                        TextEntry::make('staff_count')->label('Staff')->placeholder('—'),
                        TextEntry::make('software_users')->placeholder('—'),
                        TextEntry::make('current_process')->placeholder('—')
                            ->formatStateUsing(fn (string $state) => Lead::PROCESSES[$state] ?? $state),
                        TextEntry::make('current_software')->placeholder('—')->columnSpan(2),
                        static::longAnswer('problems', 'Main problems'),
                        static::longAnswer('required_features', 'Required features'),
                        static::longAnswer('reports_used', 'Reports'),
                        TextEntry::make('budget')->placeholder('—'),
                        TextEntry::make('deadline')->placeholder('—'),
                        TextEntry::make('decision_maker')->placeholder('—'),
                        static::longAnswer('notes', 'Internal notes')->visible(fn (Lead $record) => filled($record->notes)),
                    ]),
                Section::make('Contact')
                    ->schema([
                        TextEntry::make('stage')->badge(),
                        TextEntry::make('lost_reason')->visible(fn (Lead $record) => filled($record->lost_reason)),
                        TextEntry::make('next_follow_up_date')->label('Next follow-up')->date('d M Y')->placeholder('Not set')->weight('bold')
                            ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                            ->visible(fn (Lead $record) => $record->stage->isOpen()),
                        TextEntry::make('phone')->copyable()->url(fn (string $state) => "tel:{$state}"),
                        TextEntry::make('email')->copyable()->visible(fn (Lead $record) => filled($record->email)),
                        TextEntry::make('address')->visible(fn (Lead $record) => filled($record->address)),
                        TextEntry::make('source'),
                        TextEntry::make('assignee.name')->label('Assigned to')->placeholder('—'),
                        TextEntry::make('project.code')->label('Project')->color('primary')
                            ->url(fn (Lead $record) => $record->project_id ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                            ->visible(fn (Lead $record) => $record->isConverted()),
                    ]),
            ]);
    }

    private static function longAnswer(string $field, string $label): TextEntry
    {
        return TextEntry::make($field)->label($label)->placeholder('—')->columnSpanFull()
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('assignee')
                ->withCount(['documentRequests', 'documentRequests as received_count' => fn (Builder $q) => $q->whereNotNull('received_at')])
                ->withMax(['activities as last_contact_at' => fn (Builder $q) => $q->whereIn('type', ActivityType::contacts())], 'happened_at'))
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('next_follow_up_date IS NULL')->orderBy('next_follow_up_date')->orderByDesc('id'))
            ->columns([
                TextColumn::make('name')->label('Lead')->searchable(['name', 'business_name'])->sortable()->weight('bold')
                    ->description(fn (Lead $record) => $record->business_name),
                TextColumn::make('phone')->searchable(),
                TextColumn::make('interest')->placeholder('—')->toggleable(),
                TextColumn::make('stage')->badge(),
                TextColumn::make('next_follow_up_date')->label('Follow-up')->date('d M Y')->placeholder('—')->sortable()
                    ->color(fn (Lead $record) => $record->isFollowUpOverdue() ? 'danger' : null)
                    ->description(fn (Lead $record) => $record->isFollowUpOverdue() ? 'Overdue' : null),
                TextColumn::make('papers')->label('Papers')
                    ->state(fn (Lead $record) => $record->document_requests_count ? "{$record->received_count} of {$record->document_requests_count}" : null)
                    ->placeholder('—')
                    ->color(fn (Lead $record) => $record->received_count < $record->document_requests_count ? 'warning' : 'success'),
                TextColumn::make('last_contact_at')->label('Last contact')->placeholder('Never')->toggleable()
                    ->formatStateUsing(fn (string $state) => Carbon::parse($state)->diffForHumans()),
                TextColumn::make('source')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assignee.name')->label('Assigned')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Added')->date('d M Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('stage')->options(LeadStage::class)->multiple(),
                SelectFilter::make('source')->options(LeadSource::class),
                SelectFilter::make('assigned_to')->label('Assigned to')->relationship('assignee', 'name'),
            ])
            ->recordActions([
                LeadActions::logCall()->iconButton()->tooltip('Log call'),
                LeadActions::whatsappChat()->iconButton()->tooltip('Open WhatsApp chat'),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            DocumentRequestsRelationManager::class,
            FilesRelationManager::class,
            ActivitiesRelationManager::class,
        ];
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
