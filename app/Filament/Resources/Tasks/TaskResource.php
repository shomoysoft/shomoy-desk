<?php

namespace App\Filament\Resources\Tasks;

use App\Enums\Priority;
use App\Enums\TaskStatus;
use App\Filament\Actions\TaskActions;
use App\Filament\Forms\BusinessFields;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component as SchemaComponent;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use UnitEnum;

/** Follow-up tasks of all leads and clients. They are added on the profile of the lead or client. */
class TaskResource extends Resource
{
    protected static ?string $model = Task::class;

    protected static ?string $modelLabel = 'task';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->visibleTo(auth()->user());
    }

    /** Tasks are added on the profile of a lead or client. */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) Task::where('assigned_to', auth()->id())->overdue()->count() ?: null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Assigned to you and overdue';
    }

    public static function table(Table $table): Table
    {
        return static::taskTable($table);
    }

    /** Columns, filters and actions shared by the list, the profile tab and the dashboard. */
    public static function taskTable(Table $table, bool $showBusiness = true): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead', 'client', 'contact', 'assignee']))
            ->defaultSort('due_at')
            ->recordClasses(fn (Task $record) => $record->isOverdue() ? 'overdue-row' : null)
            ->emptyStateHeading('No tasks here')
            ->emptyStateDescription($showBusiness ? 'Tasks are added on the profile of a lead or client.' : 'Press "Add task" to plan what needs to happen next.')
            ->columns([
                TextColumn::make('title')->label('Task')->weight('bold')->wrap()->searchable()
                    ->description(fn (Task $record) => $record->contact ? "With {$record->contact->name}" : null),
                TextColumn::make('business')->label('Lead / client')->visible($showBusiness)
                    ->state(fn (Task $record) => $record->businessName())
                    ->url(fn (Task $record) => static::businessUrl($record)),
                TextColumn::make('due_at')->label('Due')->dateTime('d M Y, h:i A')->sortable()
                    ->color(fn (Task $record) => $record->isOverdue() ? 'danger' : null)
                    ->icon(fn (Task $record) => $record->isOverdue() ? Heroicon::OutlinedExclamationTriangle : null)
                    ->description(fn (Task $record) => match (true) {
                        $record->isOverdue() => 'Overdue',
                        (bool) $record->completed_at => 'Completed '.$record->completed_at->format('d M Y'),
                        default => null,
                    }),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                TextColumn::make('priority')->badge(),
                TextColumn::make('status')->badge(),
            ])
            ->filters([
                Filter::make('due')
                    ->schema([
                        DatePicker::make('from')->label('Due from')->native(false),
                        DatePicker::make('until')->label('Due until')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('due_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->whereDate('due_at', '<=', $date))),
                SelectFilter::make('assigned_to')->label('Assigned to')->options(fn () => User::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('priority')->options(Priority::class),
                SelectFilter::make('status')->options(TaskStatus::class),
            ])
            ->recordAction('view')
            ->recordActions([
                TaskActions::complete(),
                ActionGroup::make([
                    ViewAction::make()->schema(fn () => static::details()),
                    TaskActions::changeStatus(),
                    EditAction::make()->schema(function (Task $record): array {
                        $business = $record->businessFor(auth()->user());

                        return $business ? [Grid::make(2)->schema(BusinessFields::task($business, $record))] : [];
                    })->after(fn (Component $livewire) => $livewire->dispatch('profile-updated')),
                    DeleteAction::make()->after(fn (Component $livewire) => $livewire->dispatch('profile-updated')),
                ]),
            ]);
    }

    /** What is still to do comes first; completed and cancelled tasks stay in their own tabs. @return array<string, Tab> */
    public static function tabs(Builder $query): array
    {
        $overdue = (clone $query)->overdue()->count();

        return [
            'open' => Tab::make('To do')->modifyQueryUsing(fn (Builder $query) => $query->open()),
            'overdue' => Tab::make('Overdue')->badge($overdue ?: null)->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->overdue()),
            'upcoming' => Tab::make('Upcoming')->modifyQueryUsing(fn (Builder $query) => $query->upcoming()),
            'completed' => Tab::make('Completed')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TaskStatus::Completed)->reorder()->latest('completed_at')),
            'all' => Tab::make('All'),
        ];
    }

    /** @return array<int, SchemaComponent> */
    private static function details(): array
    {
        $text = fn (string $field) => TextEntry::make($field)->columnSpanFull()
            ->visible(fn (Task $record) => filled($record->{$field}))
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));

        return [
            Grid::make(2)->schema([
                TextEntry::make('business')->label('Lead / client')
                    ->state(fn (Task $record) => $record->businessName())
                    ->url(fn (Task $record) => static::businessUrl($record)),
                TextEntry::make('contact.name')->label('Related contact')->placeholder('—'),
                TextEntry::make('due_at')->label('Due')->dateTime('d M Y, h:i A')->color(fn (Task $record) => $record->isOverdue() ? 'danger' : null),
                TextEntry::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                TextEntry::make('priority')->badge(),
                TextEntry::make('status')->badge(),
                $text('description'),
                // The conversation itself is only for people who can open the lead or client.
                TextEntry::make('interaction')->label('Related interaction')->columnSpanFull()
                    ->state(fn (Task $record) => $record->interaction ? $record->interaction->happened_at->format('d M Y').' · '.$record->interaction->title() : null)
                    ->visible(fn (Task $record) => $record->interaction && $record->businessFor(auth()->user())),
                $text('completion_notes'),
                TextEntry::make('completed_at')->dateTime('d M Y, h:i A')->visible(fn (Task $record) => (bool) $record->completed_at),
                TextEntry::make('creator.name')->label('Created by')->placeholder('System'),
            ]),
        ];
    }

    private static function businessUrl(Task $task): ?string
    {
        $business = $task->businessFor(auth()->user());

        return match (true) {
            $business instanceof Client => ClientResource::getUrl('view', ['record' => $business]),
            $business instanceof Lead => LeadResource::getUrl('view', ['record' => $business]),
            default => null,
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTasks::route('/'),
        ];
    }
}
