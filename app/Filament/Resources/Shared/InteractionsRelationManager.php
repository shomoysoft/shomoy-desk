<?php

namespace App\Filament\Resources\Shared;

use App\Enums\ActivityType;
use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\ScheduleActions;
use App\Filament\Forms\BusinessFields;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Lead;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * Every meeting with a lead or client, by phone, chat or in person: what is scheduled at the top, then what was said, both the newest first.
 *
 * @property Lead|Client $ownerRecord
 */
#[On('profile-updated')]
class InteractionsRelationManager extends RelationManager
{
    protected static string $relationship = 'activities';

    protected static ?string $title = 'Meetings and notes';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $isInteraction = fn (Activity $record) => ! $record->is_planned && array_key_exists($record->type->value, ActivityType::manual());
        $color = fn (Activity $record) => $record->isPending() ? 'info' : null;

        return $table
            ->modelLabel('meeting')
            ->recordTitle(fn (Activity $record) => $record->title())
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->when($this->ownerRecord instanceof Client, fn (Builder $q) => $q->visibleTo(auth()->user()))
                ->with(['user', 'lead', 'client', 'project.client', 'contacts', 'staff'])
                ->withCount('attachments'))
            ->defaultSort(fn (Builder $query) => $query->pendingFirst()->latest('happened_at')->latest('id'))
            // Every meeting is a card of its own.
            ->contentGrid(['default' => 1])
            ->recordClasses(fn (Activity $record) => ['meeting-card', 'meeting-planned' => $record->isPending()])
            ->emptyStateHeading('Nothing here yet')
            ->emptyStateDescription('The notes of every phone call, chat and meeting are kept here, together with the meetings that are scheduled.')
            ->columns([
                Stack::make([
                    // The colored bar on top of the card: how, with who and when. For a meeting that is still to come it is in the middle.
                    Stack::make([
                        IconColumn::make('method_icon')
                            ->state(fn (Activity $record) => $record->type->value)
                            ->icon(fn (Activity $record) => $record->type->getIcon())
                            ->color(fn (Activity $record) => $color($record) ?? 'gray'),
                        Stack::make([
                            TextColumn::make('contacts.name')->size('base')->weight('bold')->color($color)->wrap()->searchable()
                                ->state(fn (Activity $record) => $this->people($record)),
                            Stack::make([
                                TextColumn::make('happened_at')->weight('medium')->color($color)->dateTime('d M Y, h:i A'),
                                TextColumn::make('type')->color(fn (Activity $record) => $color($record) ?? 'gray')
                                    ->state(fn (Activity $record) => $record->is_planned ? ($record->type->methodLabel() ?? 'Meeting') : $record->type->getLabel()),
                                TextColumn::make('schedule_status')->badge(),
                            ])->extraAttributes(['class' => 'meeting-when']),
                        ])->extraAttributes(['class' => 'meeting-who']),
                    ])->extraAttributes(['class' => 'meeting-head']),
                    Stack::make([
                        TextColumn::make('subject')->weight('bold')->color($color)->wrap()->searchable(),
                        static::text('agenda', 'For: ')->color($color),
                        static::text('description')->searchable(),
                        // Only older entries have these.
                        TextColumn::make('team')->icon('heroicon-o-identification')->color('gray')->wrap()
                            ->state(fn (Activity $record) => $record->staff->isNotEmpty() ? 'Our team: '.$record->staff->pluck('name')->implode(', ') : null),
                        static::text('client_notes', 'Client: '),
                        static::text('decisions', 'Agreed: '),
                        static::text('next_action', 'Next: '),
                        TextColumn::make('attachments_count')->icon('heroicon-o-paper-clip')->color('gray')
                            ->state(fn (Activity $record) => $record->attachments_count ? "{$record->attachments_count} attachment(s)" : null),
                        TextColumn::make('user.name')->size('xs')->color('gray')->prefix('By ')->placeholder('System'),
                    ])->space(1)->extraAttributes(['class' => 'meeting-body']),
                ]),
            ])
            ->filters([
                SelectFilter::make('show')
                    ->options(['unanswered' => 'Calls without an answer', 'all' => 'Everything, with status changes and uploads'])
                    ->placeholder('Meetings and notes')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'all' => $query,
                        'unanswered' => $query->whereIn('type', ActivityType::unanswered()),
                        default => $query->whereIn('type', ActivityType::recorded()),
                    }),
            ])
            ->headerActions([
                InteractionActions::add()->record(fn () => $this->ownerRecord),
            ])
            ->recordAction('view')
            ->recordActions([
                ScheduleActions::complete()->iconButton()->tooltip('Write notes'),
                ScheduleActions::reschedule()->iconButton()->tooltip('Reschedule'),
                ScheduleActions::cancel()->iconButton()->tooltip('Cancel'),
                InteractionActions::copy()->iconButton()->tooltip('Copy text')
                    ->visible(fn (Activity $record) => $isInteraction($record) || ($record->is_planned && filled($record->agenda))),
                ViewAction::make()->iconButton()->visible($isInteraction)->slideOver()->schema(fn () => static::details())
                    ->extraModalFooterActions([InteractionActions::copy()]),
                EditAction::make()->iconButton()->visible($isInteraction)
                    ->schema(fn (Activity $record) => [Grid::make(2)->schema(BusinessFields::interaction($record))])
                    ->mutateRecordDataUsing(fn (Activity $record, array $data) => [...$data, 'contact_ids' => $record->contacts->modelKeys()])
                    ->using(fn (Activity $record, array $data) => DB::transaction(function () use ($record, $data) {
                        $record->update(Arr::except($data, 'contact_ids'));
                        $record->setContacts($data['contact_ids'] ?? []);
                    }))
                    ->after(fn () => $this->dispatch('profile-updated')),
                ScheduleActions::delete()->iconButton()->tooltip('Delete')
                    ->visible(fn (Activity $record) => $record->is_planned || in_array($record->type->value, ActivityType::recorded(), true)),
            ])
            ->paginated([10, 25, 50]);
    }

    /** Everything recorded about one interaction. Older ones have more details than the form asks for now. @return array<int, Component> */
    public static function details(): array
    {
        $text = fn (string $field, string $label) => TextEntry::make($field)->label($label)->columnSpanFull()
            ->visible(fn (Activity $record) => filled($record->{$field}))
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));

        return [
            Grid::make(2)->schema([
                TextEntry::make('type')->badge(),
                TextEntry::make('happened_at')->label('Date and time')->dateTime('d M Y, h:i A'),
                TextEntry::make('subject')->label('Title')->placeholder('—')->weight('bold')->columnSpanFull(),
                $text('description', 'Notes'),
                TextEntry::make('user.name')->label('Recorded by')->placeholder('System'),
                TextEntry::make('direction')->visible(fn (Activity $record) => (bool) $record->direction),
                TextEntry::make('contacts')->label('Contact persons')->columnSpanFull()->listWithLineBreaks()
                    ->visible(fn (Activity $record) => $record->contacts->isNotEmpty())
                    ->state(fn (Activity $record) => $record->contacts->map(fn (Contact $contact) => $contact->label())->all()),
                TextEntry::make('staff.name')->label('Our team')->badge()->color('gray')->columnSpanFull()
                    ->visible(fn (Activity $record) => $record->staff->isNotEmpty()),
                $text('agenda', 'Agenda'),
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

    /** Who the meeting is with. Without a recorded person it is the primary contact. @return array<int, string> */
    private function people(Activity $record): array
    {
        if ($record->contacts->isNotEmpty()) {
            return $record->contacts->pluck('name')->all();
        }

        return in_array($record->type, [...ActivityType::contacts(), ...ActivityType::unanswered()], true) || $record->is_planned
            ? array_filter([$this->ownerRecord->primaryContact?->name])
            : [];
    }

    private static function text(string $field, string $prefix = ''): TextColumn
    {
        return TextColumn::make($field)->wrap()
            ->formatStateUsing(fn (string $state) => new HtmlString(e($prefix).nl2br(e(Str::limit($state, 1000)))));
    }
}
