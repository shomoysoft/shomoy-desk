<?php

namespace App\Filament\Resources\Proposals;

use App\Enums\ProposalStatus;
use App\Filament\Actions\PdfActions;
use App\Filament\Forms\ProjectSelect;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Proposals\Pages\CreateProposal;
use App\Filament\Resources\Proposals\Pages\EditProposal;
use App\Filament\Resources\Proposals\Pages\ListProposals;
use App\Models\Project;
use App\Models\Proposal;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ProposalResource extends Resource
{
    protected static ?string $model = Proposal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Proposals & Quotations';

    protected static ?string $recordTitleAttribute = 'number';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'title', 'project.client.company_name'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Title' => $record->title, 'Total' => taka($record->total)];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Group::make([
                    Section::make('Proposal')
                        ->columns(2)
                        ->schema([
                            ProjectSelect::make()
                                ->afterStateUpdated(function ($state, Get $get, Set $set) {
                                    if ($state && blank($get('title')) && $project = static::ownProject($state)) {
                                        $set('title', $project->name);
                                    }
                                })
                                ->columnSpanFull(),
                            TextInput::make('title')->required()->maxLength(255)->columnSpanFull()
                                ->default(fn () => static::ownProject(request()->integer('project_id'))?->name),
                            TextInput::make('package_name')->label('Package')->placeholder('e.g. Starter Dynamic System')->maxLength(255),
                            TextInput::make('timeline')->placeholder('e.g. 3–5 weeks')->maxLength(255),
                            TextInput::make('payment_terms')->label('Payment schedule')
                                ->datalist(['50% advance, 50% on delivery', '40% advance, 30% on demo, 30% on delivery', '100% advance'])
                                ->default('50% advance, 50% on delivery')
                                ->maxLength(255)
                                ->columnSpanFull(),
                            Textarea::make('introduction')->rows(3)->columnSpanFull()
                                ->placeholder('A short paragraph about the client\'s need and how Shomoysoft will solve it.'),
                            Textarea::make('scope')->label('Scope of work / features')->rows(6)->columnSpanFull()
                                ->default(fn () => static::ownProject(request()->integer('project_id'))?->lead?->required_features)
                                ->placeholder("• Responsive website\n• Admin panel\n• Booking management\n• …"),
                        ]),

                    Section::make('Pricing')
                        ->schema([
                            Repeater::make('items')
                                ->hiddenLabel()
                                ->schema([
                                    TextInput::make('description')->required()->columnSpan(3),
                                    TextInput::make('quantity')->numeric()->default(1)->minValue(1)->required()->live(onBlur: true),
                                    TextInput::make('unit_price')->label('Unit price')->numeric()->prefix('৳')->required()->live(onBlur: true),
                                    Textarea::make('details')->rows(1)->placeholder('Optional details')->columnSpanFull(),
                                ])
                                ->columns(5)
                                ->default([['description' => '', 'quantity' => 1, 'unit_price' => null]])
                                ->addActionLabel('Add item')
                                ->reorderable()
                                ->collapsible()
                                ->itemLabel(fn (array $state) => $state['description'] ?? null)
                                ->live()
                                ->minItems(1),
                            TextInput::make('discount')->numeric()->prefix('৳')->default(0)->minValue(0)->live(onBlur: true),
                            TextEntry::make('total_preview')
                                ->label('Total')
                                ->state(fn (Get $get) => taka(max(0, static::itemsTotal($get('items')) - (float) $get('discount'))))
                                ->size('lg')
                                ->weight('bold'),
                        ]),

                    Section::make('Terms & conditions')
                        ->collapsible()
                        ->schema([
                            Textarea::make('terms')->hiddenLabel()->rows(5)->default(fn () => setting('proposal_terms')),
                        ]),
                ])->columnSpan(2),

                Section::make('Details')
                    ->schema([
                        TextEntry::make('number')->weight('bold')->copyable()->visibleOn('edit'),
                        Select::make('status')->options(ProposalStatus::class)->default(ProposalStatus::Draft)->required()->native(false)
                            ->helperText('Sent / Accepted also moves the project forward.'),
                        DatePicker::make('issue_date')->default(today())->required()->native(false)->displayFormat('d M Y'),
                        DatePicker::make('valid_until')->default(today()->addDays(15))->native(false)->displayFormat('d M Y'),
                    ]),
            ]);
    }

    private static function ownProject(int|string|null $id): ?Project
    {
        return Project::visibleTo(auth()->user())->find($id);
    }

    public static function itemsTotal(?array $items): float
    {
        return (float) collect($items ?? [])
            ->sum(fn ($item) => (float) ($item['quantity'] ?? 1) * (float) ($item['unit_price'] ?? 0));
    }

    public static function table(Table $table): Table
    {
        $inRelationManager = fn ($livewire) => $livewire instanceof RelationManager;

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->visibleTo(auth()->user())->with('project.client'))
            ->defaultSort('issue_date', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->weight('bold')
                    ->description(fn (Proposal $record) => $record->issue_date->format('d M Y')),
                TextColumn::make('title')->searchable()->wrap()
                    ->description(fn (Proposal $record) => $record->package_name),
                TextColumn::make('project.client.company_name')->label('Client')
                    ->url(fn (Proposal $record) => ProjectResource::canAccess() ? ProjectResource::getUrl('view', ['record' => $record->project_id]) : null)
                    ->description(fn (Proposal $record) => $record->project->code)
                    ->hidden($inRelationManager),
                TextColumn::make('total')->numeric(0)->prefix('৳')->sortable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('valid_until')->date('d M Y')->placeholder('—')->toggleable()
                    ->color(fn (Proposal $record) => $record->valid_until?->isPast() && $record->status === ProposalStatus::Sent ? 'danger' : null),
            ])
            ->filters([
                SelectFilter::make('status')->options(ProposalStatus::class),
            ])
            ->recordActions([
                PdfActions::proposal(),
                ActionGroup::make([
                    EditAction::make()->url(fn (Proposal $record) => static::getUrl('edit', ['record' => $record])),
                    static::statusAction('markSent', 'Mark as sent', ProposalStatus::Sent, Heroicon::OutlinedPaperAirplane, 'info'),
                    static::statusAction('markAccepted', 'Mark as accepted', ProposalStatus::Accepted, Heroicon::OutlinedCheckBadge, 'success'),
                    static::statusAction('markRejected', 'Mark as rejected', ProposalStatus::Rejected, Heroicon::OutlinedXCircle, 'danger'),
                    ReplicateAction::make()
                        ->label('Duplicate')
                        ->excludeAttributes(['number', 'status', 'total'])
                        ->beforeReplicaSaved(fn (Proposal $replica) => $replica->fill(['issue_date' => today(), 'status' => ProposalStatus::Draft]))
                        ->successRedirectUrl(fn (Proposal $replica) => static::getUrl('edit', ['record' => $replica])),
                    DeleteAction::make(),
                ]),
            ]);
    }

    private static function statusAction(string $name, string $label, ProposalStatus $status, Heroicon $icon, string $color): Action
    {
        return Action::make($name)
            ->authorize('update')
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (Proposal $record) => $record->status !== $status)
            ->action(fn (Proposal $record) => $record->update(['status' => $status]));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProposals::route('/'),
            'create' => CreateProposal::route('/create'),
            'edit' => EditProposal::route('/{record}/edit'),
        ];
    }
}
