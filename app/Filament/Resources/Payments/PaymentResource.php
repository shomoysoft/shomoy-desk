<?php

namespace App\Filament\Resources\Payments;

use App\Enums\PaymentMethod;
use App\Filament\Actions\PdfActions;
use App\Filament\Actions\RecordPaymentAction;
use App\Filament\Forms\ProjectSelect;
use App\Filament\Resources\Payments\Pages\CreatePayment;
use App\Filament\Resources\Payments\Pages\EditPayment;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Projects\ProjectResource;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Services\DocumentGenerator;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Payments & Receipts';

    protected static ?string $recordTitleAttribute = 'receipt_number';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['receipt_number', 'reference', 'project.name', 'project.client.company_name'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Project' => $record->project->name, 'Amount' => taka($record->amount), 'Date' => $record->paid_at->format('d M Y')];
    }

    /** Payment form; pass a project to fix it instead of showing a picker. */
    public static function formFields(?Project $project = null): array
    {
        $projectId = fn (Get $get) => $project?->id ?? $get('project_id');

        return [
            ...($project ? [] : [
                ProjectSelect::make()
                    ->afterStateUpdated(fn (Set $set) => $set('payment_request_id', null))
                    ->columnSpanFull(),
            ]),
            Select::make('payment_request_id')
                ->label('Against payment request')
                ->placeholder('None (general payment)')
                ->options(fn (Get $get, ?Payment $record) => PaymentRequest::visibleTo(auth()->user())
                    ->where('project_id', $projectId($get))
                    ->where(fn (Builder $q) => $q->open()->orWhere('id', $record?->payment_request_id))
                    ->get()
                    ->mapWithKeys(fn (PaymentRequest $r) => [$r->id => $r->label()]))
                ->live()
                ->afterStateUpdated(function ($state, Set $set) {
                    if ($state && $request = PaymentRequest::visibleTo(auth()->user())->find($state)) {
                        $set('amount', $request->balance());
                    }
                })
                ->native(false)
                ->columnSpanFull(),
            ...RecordPaymentAction::fields(),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(2)
                ->schema(static::formFields())
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $inRelationManager = fn ($livewire) => $livewire instanceof RelationManager;

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['project.client', 'paymentRequest', 'receiver']))
            ->defaultSort('paid_at', 'desc')
            ->columns([
                TextColumn::make('receipt_number')->label('Receipt')->searchable()->sortable()->weight('bold')
                    ->description(fn (Payment $record) => $record->paid_at->format('d M Y')),
                TextColumn::make('project.name')->label('Project')->searchable(['name', 'code'])->wrap()
                    ->description(fn (Payment $record) => $record->project->client->company_name)
                    ->url(fn (Payment $record) => ProjectResource::canAccess() ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                    ->hidden($inRelationManager),
                TextColumn::make('paymentRequest.number')->label('For')->placeholder('General')
                    ->description(fn (Payment $record) => $record->paymentRequest?->stage),
                TextColumn::make('method')->badge()->color('gray'),
                TextColumn::make('reference')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('amount')->numeric(0)->prefix('৳')->sortable()->color('success')->weight('bold')
                    ->summarize(Sum::make()->label('Total')->numeric(0)->prefix('৳')),
                TextColumn::make('receiver.name')->label('Received by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('method')->options(PaymentMethod::class),
                SelectFilter::make('project_id')->label('Project')->relationship('project', 'name', fn (Builder $query) => $query->visibleTo(auth()->user()))->searchable()->preload(),
                Filter::make('paid_at')
                    ->schema([
                        DatePicker::make('from')->native(false),
                        DatePicker::make('until')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('paid_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('paid_at', '<=', $date)))
                    ->indicateUsing(fn (array $data) => array_filter([
                        ($data['from'] ?? null) ? 'From '.Carbon::parse($data['from'])->format('d M Y') : null,
                        ($data['until'] ?? null) ? 'Until '.Carbon::parse($data['until'])->format('d M Y') : null,
                    ])),
            ])
            ->recordActions([
                PdfActions::receipt(),
                EditAction::make()->iconButton()
                    ->after(function (Payment $record, $livewire) {
                        DocumentGenerator::receipt($record->refresh());
                        $livewire->dispatch('project-finance-updated');
                    }),
                DeleteAction::make()->iconButton()
                    ->after(fn ($livewire) => $livewire->dispatch('project-finance-updated')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
            'create' => CreatePayment::route('/create'),
            'edit' => EditPayment::route('/{record}/edit'),
        ];
    }
}
