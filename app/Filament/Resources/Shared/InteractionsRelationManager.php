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
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * Every meeting with a lead or client, by phone, chat or in person: what was said and what is scheduled, the newest first.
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

        return $table
            ->modelLabel('meeting')
            ->recordTitle(fn (Activity $record) => $record->title())
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->when($this->ownerRecord instanceof Client, fn (Builder $q) => $q->visibleTo(auth()->user()))
                ->with(['user', 'lead', 'client', 'project.client', 'contacts', 'staff'])
                ->withCount('attachments'))
            ->defaultSort(fn (Builder $query) => $query->latest('happened_at')->latest('id'))
            ->recordClasses(fn (Activity $record) => $record->isPending() ? 'planned-row' : null)
            ->emptyStateHeading('Nothing here yet')
            ->emptyStateDescription('The notes of every phone call, chat and meeting are kept here, together with the meetings that are scheduled.')
            ->columns([
                Split::make([
                    Stack::make([
                        TextColumn::make('type')->badge()
                            ->state(fn (Activity $record) => $record->is_planned ? 'Meeting' : $record->type->getLabel())
                            ->icon(fn (Activity $record) => $record->is_planned ? Heroicon::OutlinedCalendarDays : $record->type->getIcon())
                            ->color(fn (Activity $record) => $record->is_planned ? 'info' : 'gray'),
                        TextColumn::make('schedule_status')->badge(),
                        TextColumn::make('happened_at')->dateTime('d M Y, h:i A'),
                        TextColumn::make('user.name')->color('gray')->prefix('By ')->placeholder('System'),
                    ])->space(1)->grow(false),
                    Stack::make([
                        TextColumn::make('subject')->weight('bold')->wrap()->searchable(),
                        TextColumn::make('method')->icon(fn (Activity $record) => $record->type->getIcon())
                            ->state(fn (Activity $record) => $record->is_planned ? $record->type->methodLabel() : null),
                        static::text('agenda', 'For: '),
                        static::text('description')->searchable(),
                        // Only older entries have these.
                        TextColumn::make('contacts.name')->icon('heroicon-o-users')->color('primary')->wrap()->searchable(),
                        TextColumn::make('team')->icon('heroicon-o-identification')->color('gray')->wrap()
                            ->state(fn (Activity $record) => $record->staff->isNotEmpty() ? 'Our team: '.$record->staff->pluck('name')->implode(', ') : null),
                        static::text('client_notes', 'Client: '),
                        static::text('decisions', 'Agreed: '),
                        static::text('next_action', 'Next: '),
                        TextColumn::make('attachments_count')->icon('heroicon-o-paper-clip')->color('gray')
                            ->state(fn (Activity $record) => $record->attachments_count ? "{$record->attachments_count} attachment(s)" : null),
                    ])->space(1),
                ])->from('md'),
            ])
            ->filters([
                SelectFilter::make('show')
                    ->options(['all' => 'Everything, with status changes and uploads'])
                    ->placeholder('Meetings and notes')
                    ->query(fn (Builder $query, array $data) => ($data['value'] ?? null) === 'all'
                        ? $query
                        : $query->whereIn('type', array_keys(ActivityType::manual()))),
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
                    ->after(fn () => $this->dispatch('profile-updated')),
                ScheduleActions::delete()->iconButton()->tooltip('Delete')
                    ->visible(fn (Activity $record) => $record->is_planned || $isInteraction($record)),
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

    private static function text(string $field, string $prefix = ''): TextColumn
    {
        return TextColumn::make($field)->wrap()
            ->formatStateUsing(fn (string $state) => new HtmlString(e($prefix).nl2br(e(Str::limit($state, 1000)))));
    }
}
