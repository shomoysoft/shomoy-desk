<?php

namespace App\Filament\Resources\Shared;

use App\Enums\ActivityType;
use App\Filament\Actions\InteractionActions;
use App\Filament\Forms\BusinessFields;
use App\Filament\Forms\FilesUpload;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Lead;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * Every conversation with a lead or client as a timeline, newest first.
 *
 * @property Lead|Client $ownerRecord
 */
#[On('profile-updated')]
class InteractionsRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static ?string $title = 'Interactions';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $isManual = fn (Activity $record) => array_key_exists($record->type->value, ActivityType::manual());

        return $table
            ->modelLabel('interaction')
            ->recordTitle(fn (Activity $record) => $record->title())
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->when($this->ownerRecord instanceof Client, fn (Builder $q) => $q->visibleTo(auth()->user()))
                ->with(['user', 'lead', 'client', 'project.client', 'contacts', 'staff'])
                ->withCount('attachments'))
            ->defaultSort(fn (Builder $query) => $query->latest('happened_at')->latest('id'))
            ->emptyStateHeading('No interactions yet')
            ->emptyStateDescription('Press "Add interaction" after every call, chat or meeting.')
            ->columns([
                Split::make([
                    Stack::make([
                        TextColumn::make('type')->badge(),
                        TextColumn::make('planned')->badge()
                            ->state(fn (Activity $record) => $record->plannedStatus())
                            ->color(fn (Activity $record) => $record->happened_at->isFuture() ? 'info' : 'warning'),
                        TextColumn::make('happened_at')->dateTime('d M Y, h:i A'),
                        TextColumn::make('direction')->color('gray'),
                        TextColumn::make('user.name')->color('gray')->prefix('By ')->placeholder('System'),
                    ])->space(1)->grow(false),
                    Stack::make([
                        TextColumn::make('subject')->weight('bold')->wrap()->searchable(),
                        TextColumn::make('contacts.name')->icon('heroicon-o-users')->color('primary')->wrap()->searchable(),
                        TextColumn::make('team')->icon('heroicon-o-identification')->color('gray')->wrap()
                            ->state(fn (Activity $record) => $record->staff->isNotEmpty() ? 'Our team: '.$record->staff->pluck('name')->implode(', ') : null),
                        static::text('agenda', 'Agenda: ')->state(fn (Activity $record) => $record->is_planned ? $record->agenda : null),
                        static::text('description')->searchable(),
                        static::text('client_notes', 'Client: '),
                        static::text('decisions', 'Agreed: '),
                        static::text('next_action', 'Next: '),
                        TextColumn::make('follow_up_date')->date('d M Y')->prefix('Follow-up: ')->color('primary'),
                        TextColumn::make('attachments_count')->icon('heroicon-o-paper-clip')->color('gray')
                            ->state(fn (Activity $record) => $record->attachments_count ? "{$record->attachments_count} attachment(s)" : null),
                    ])->space(1),
                ])->from('md'),
            ])
            ->filters([
                SelectFilter::make('type')->label('Communication type')->options(ActivityType::manual()),
                SelectFilter::make('contact')->label('Contact person')
                    ->options(fn () => $this->ownerRecord->contacts()->orderBy('name')->get()->mapWithKeys(fn (Contact $contact) => [$contact->id => $contact->label()]))
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn (Builder $q, $id) => $q->whereHas('contacts', fn (Builder $contact) => $contact->whereKey($id)))),
                SelectFilter::make('show')
                    ->options(['all' => 'Everything, with status changes and uploads'])
                    ->placeholder('Interactions only')
                    ->query(fn (Builder $query, array $data) => ($data['value'] ?? null) === 'all'
                        ? $query
                        : $query->whereIn('type', array_keys(ActivityType::manual()))),
            ])
            ->headerActions([
                InteractionActions::add()
                    ->record(fn () => $this->ownerRecord)
                    ->after(fn () => $this->dispatch('profile-updated')),
                ...($this->ownerRecord instanceof Lead ? [
                    InteractionActions::planMeeting()
                        ->record(fn () => $this->ownerRecord)
                        ->after(fn () => $this->dispatch('profile-updated')),
                ] : []),
            ])
            ->recordAction('view')
            ->recordActions([
                InteractionActions::recordResult($this->ownerRecord)->after(fn () => $this->dispatch('profile-updated')),
                ViewAction::make()->iconButton()->visible($isManual)->slideOver()->schema(fn () => static::details()),
                EditAction::make()->iconButton()
                    ->visible($isManual)
                    ->schema(fn (Activity $record) => [
                        Grid::make(2)->schema([
                            ...($record->is_planned ? BusinessFields::meeting($this->ownerRecord, $record) : [
                                ...BusinessFields::interaction($this->ownerRecord, $record),
                                BusinessFields::interactionDetails($this->ownerRecord, $record),
                            ]),
                        ]),
                    ])
                    ->mutateRecordDataUsing(fn (Activity $record, array $data) => [
                        ...$data, 'contact_ids' => $record->contacts->modelKeys(), 'staff_ids' => $record->staff->modelKeys(),
                    ])
                    ->using(function (Activity $record, array $data): void {
                        $record->update(Arr::except($data, ['contact_ids', 'staff_ids', 'files', 'file_names']));
                        $record->contacts()->sync($data['contact_ids'] ?? []);

                        if (isset($data['staff_ids'])) {
                            $record->staff()->sync($data['staff_ids']);
                        }

                        $record->attachFiles(FilesUpload::files($data));
                    })
                    ->after(fn () => $this->dispatch('profile-updated')),
                InteractionActions::cancelMeeting($this->ownerRecord)->iconButton()->after(fn () => $this->dispatch('profile-updated')),
                DeleteAction::make()->iconButton()->visible(fn (Activity $record) => $isManual($record) && ! $record->is_planned)
                    ->modalDescription('Only delete interactions added by mistake. Attachments stay under Documents.')
                    ->after(fn () => $this->dispatch('profile-updated')),
            ])
            ->paginated([10, 25, 50]);
    }

    /** Everything recorded about one interaction. @return array<int, Component> */
    public static function details(): array
    {
        $text = fn (string $field, string $label) => TextEntry::make($field)->label($label)->columnSpanFull()
            ->visible(fn (Activity $record) => filled($record->{$field}))
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));

        return [
            Grid::make(2)->schema([
                TextEntry::make('type')->label('Communication type')->badge(),
                TextEntry::make('happened_at')->label('Date and time')->dateTime('d M Y, h:i A'),
                TextEntry::make('direction')->placeholder('—'),
                TextEntry::make('user.name')->label('Recorded by')->placeholder('System'),
                TextEntry::make('contacts')->label('Contact persons')->placeholder('—')->columnSpanFull()->listWithLineBreaks()
                    ->state(fn (Activity $record) => $record->contacts->map(fn (Contact $contact) => $contact->label())->all()),
                TextEntry::make('staff.name')->label('Our team')->badge()->color('gray')->columnSpanFull()
                    ->visible(fn (Activity $record) => $record->staff->isNotEmpty()),
                TextEntry::make('subject')->placeholder('—')->weight('bold')->columnSpanFull(),
                $text('agenda', 'Agenda'),
                $text('description', 'Discussion details'),
                $text('client_notes', 'Questions and concerns of the client'),
                $text('our_questions', 'Questions we asked'),
                $text('decisions', 'Decisions and agreements'),
                $text('next_action', 'Next action'),
                TextEntry::make('follow_up_date')->label('Follow-up date')->date('d M Y')->visible(fn (Activity $record) => (bool) $record->follow_up_date),
                RepeatableEntry::make('attachments')->columnSpanFull()
                    ->visible(fn (Activity $record) => $record->attachments->isNotEmpty())
                    ->schema([
                        TextEntry::make('file_name')->hiddenLabel()->icon('heroicon-o-paper-clip')->color('primary')
                            ->url(fn (Document $record) => $record->viewUrl(), shouldOpenInNewTab: true),
                    ]),
            ]),
        ];
    }

    private static function text(string $field, string $prefix = ''): TextColumn
    {
        return TextColumn::make($field)->wrap()
            ->formatStateUsing(fn (string $state) => new HtmlString(e($prefix).nl2br(e(Str::limit($state, 300)))));
    }
}
