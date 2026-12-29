<?php

namespace App\Filament\Resources\PaymentRequests;

use App\Enums\PaymentRequestStatus;
use App\Filament\Actions\PdfActions;
use App\Filament\Actions\RecordPaymentAction;
use App\Filament\Forms\ProjectSelect;
use App\Filament\Resources\PaymentRequests\Pages\CreatePaymentRequest;
use App\Filament\Resources\PaymentRequests\Pages\EditPaymentRequest;
use App\Filament\Resources\PaymentRequests\Pages\ListPaymentRequests;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\PaymentRequest;
use App\Models\Project;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Proforma invoices: "please pay stage X of the project". */
class PaymentRequestResource extends Resource
{
    protected static ?string $model = PaymentRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Payment Requests';

    protected static ?string $modelLabel = 'payment request';

    protected static ?string $recordTitleAttribute = 'number';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'stage', 'project.name', 'project.client.company_name'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Project' => $record->project->name, 'Amount' => taka($record->amount)];
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()->overdue()->count() ?: null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Overdue';
    }

    /**
     * Form fields; pass a project to fix it (relation manager / project page) instead of showing a picker.
     */
    public static function formFields(?Project $project = null): array
    {
        // Without access to money totals the amount is typed by hand.
        $projectValue = fn (Get $get): float => auth()->user()->canSeeMoney()
            ? (float) ($project?->total_value ?? Project::visibleTo(auth()->user())->whereKey($get('project_id'))->value('total_value') ?? 0)
            : 0;

        return [
            ...($project ? [] : [ProjectSelect::make()->columnSpanFull()]),
            TextInput::make('stage')
                ->label('Payment stage')
                ->datalist(PaymentRequest::STAGES)
                ->placeholder('e.g. Project Commencement')
                ->required()
                ->maxLength(255)
                ->columnSpanFull(),
            TextInput::make('percentage')
                ->numeric()
                ->suffix('%')
                ->minValue(0)
                ->maxValue(100)
                ->live(onBlur: true)
                ->helperText(fn (Get $get) => auth()->user()->canSeeMoney() ? 'Project value: '.taka($projectValue($get)) : null)
                ->afterStateUpdated(function ($state, Get $get, Set $set) use ($projectValue) {
                    if (filled($state) && $projectValue($get) > 0) {
                        $set('amount', round($projectValue($get) * (float) $state / 100, 2));
                    }
                }),
            TextInput::make('amount')->numeric()->prefix('৳')->minValue(1)->required(),
            DatePicker::make('issue_date')->default(today())->required()->native(false)->displayFormat('d M Y'),
            DatePicker::make('due_date')
                ->default(fn () => today()->addDays((int) setting('payment_due_days')))
                ->afterOrEqual('issue_date')
                ->native(false)
                ->displayFormat('d M Y'),
            Textarea::make('notes')->rows(2)->placeholder('Optional note printed on the invoice')->columnSpanFull(),
            Select::make('status')
                ->options(PaymentRequestStatus::class)
                ->native(false)
                ->visibleOn('edit')
                ->helperText('Updated automatically when payments are recorded. Change manually only to cancel.'),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema(static::formFields())->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $inRelationManager = fn ($livewire) => $livewire instanceof RelationManager;

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['project.client', 'payments']))
            ->defaultSort('issue_date', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->weight('bold')
                    ->description(fn (PaymentRequest $record) => $record->issue_date->format('d M Y')),
                TextColumn::make('project.name')->label('Project')->searchable(['name', 'code'])->wrap()
                    ->description(fn (PaymentRequest $record) => $record->project->client->company_name)
                    ->url(fn (PaymentRequest $record) => ProjectResource::canAccess() ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                    ->hidden($inRelationManager),
                TextColumn::make('stage')->searchable()->wrap()
                    ->description(fn (PaymentRequest $record) => $record->percentage ? rtrim(rtrim((string) $record->percentage, '0'), '.').'%' : null),
                TextColumn::make('amount')->numeric(0)->prefix('৳')->sortable(),
                TextColumn::make('paid')->label('Paid')
                    ->state(fn (PaymentRequest $record) => (float) $record->payments->sum('amount'))
                    ->numeric(0)->prefix('৳')->color('success'),
                TextColumn::make('due_date')->label('Due')->date('d M Y')->sortable()->placeholder('—')
                    ->color(fn (PaymentRequest $record) => $record->isOverdue() ? 'danger' : null)
                    ->description(fn (PaymentRequest $record) => $record->isOverdue() ? 'Overdue '.$record->due_date->diffForHumans(syntax: true) : null),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                SelectFilter::make('status')->options(PaymentRequestStatus::class)->multiple(),
                Filter::make('overdue')->label('Overdue only')->query(fn (Builder $query) => $query->overdue()),
                SelectFilter::make('project_id')->label('Project')->relationship('project', 'name', fn (Builder $query) => $query->visibleTo(auth()->user()))->searchable()->preload(),
            ])
            ->recordActions([
                RecordPaymentAction::forPaymentRequest()->after(fn ($livewire) => $livewire->dispatch('project-finance-updated')),
                PdfActions::paymentRequest(),
                ActionGroup::make([
                    EditAction::make(),
                    Action::make('cancel')
                        ->authorize('update')
                        ->label('Cancel request')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (PaymentRequest $record) => $record->status === PaymentRequestStatus::Pending)
                        ->action(function (PaymentRequest $record, $livewire) {
                            $record->update(['status' => PaymentRequestStatus::Cancelled]);
                            $livewire->dispatch('project-finance-updated');
                        }),
                    DeleteAction::make()->visible(fn (PaymentRequest $record) => $record->payments->isEmpty()),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentRequests::route('/'),
            'create' => CreatePaymentRequest::route('/create'),
            'edit' => EditPaymentRequest::route('/{record}/edit'),
        ];
    }
}
