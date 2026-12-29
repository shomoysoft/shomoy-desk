<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Enums\Priority;
use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use App\Enums\RequirementStatus;
use App\Filament\Forms\BusinessFields;
use App\Filament\Forms\QuestionFields;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\LeadQuestionAnswer;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * The questions prepared for a lead, and what the lead answered.
 *
 * @property Lead $ownerRecord
 */
#[On('profile-updated')]
class QuestionsRelationManager extends RelationManager
{
    protected static string $relationship = 'questions';

    protected static ?string $title = 'Questions and answers';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(QuestionFields::question());
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = $this->ownerRecord->questions()->toBase()->reorder()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'all' => Tab::make('All')->badge($counts->sum() ?: null),
            ...collect(QuestionStatus::cases())->mapWithKeys(fn (QuestionStatus $status) => [
                $status->value => Tab::make($status->getLabel())
                    ->badge($counts[$status->value] ?? null)
                    ->badgeColor($status->getColor())
                    ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status)),
            ]),
        ];
    }

    public function table(Table $table): Table
    {
        $canUpdate = fn () => auth()->user()->can('update', $this->ownerRecord);

        return $table
            ->modelLabel('question')
            ->recordTitle(fn (LeadQuestion $record) => Str::limit($record->text, 80))
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['lead.participants', 'answers.user', 'answers.interaction', 'followUps.user', 'followUps.interaction']))
            ->defaultSort(fn (Builder $query) => $query->orderBy('position')->orderBy('id'))
            // Moving questions while some are hidden would mix up the order.
            ->reorderable('position', fn () => $canUpdate() && $this->activeTab === 'all' && ! $this->isFiltered())
            ->emptyStateHeading('No questions here')
            ->emptyStateDescription('Pick questions from the question bank or write your own before you call.')
            ->columns([
                TextColumn::make('text')->label('Question')->weight('bold')->wrap()->searchable()
                    ->description(fn (LeadQuestion $record) => $record->category->getLabel()),
                // Hidden on phones, so the buttons fit; tapping the question shows its answers.
                TextColumn::make('current_answer')->label('Answer')->visibleFrom('md')->wrap()->placeholder('—')
                    ->state(fn (LeadQuestion $record) => ($answer = $record->answers->first()) ? Str::limit($answer->answer, 200)
                        // Without a value the hint below it would not show.
                        : ($record->status === QuestionStatus::NeedsClarification ? 'No answer yet' : null))
                    ->description(fn (LeadQuestion $record) => $record->status === QuestionStatus::NeedsClarification ? static::clarificationHint($record) : null),
                TextColumn::make('status')->badge()
                    ->description(fn (LeadQuestion $record) => $record->status === QuestionStatus::NeedsClarification && ($open = $record->openFollowUps()->count())
                        ? $open.' '.Str::plural('follow-up', $open).' open'
                        : null),
                TextColumn::make('answered')->label('Answered')->visibleFrom('md')->placeholder('—')->toggleable()
                    ->state(fn (LeadQuestion $record) => $record->answers->first()?->answered_at->format('d M Y'))
                    ->description(fn (LeadQuestion $record) => $record->answers->first()?->user?->name),
            ])
            ->filters([
                SelectFilter::make('category')->options(QuestionCategory::class),
            ])
            ->headerActions([
                Action::make('askNext')
                    ->authorize($canUpdate)
                    ->label('Start asking')
                    ->icon(Heroicon::OutlinedPlay)
                    ->color('success')
                    ->visible(fn () => $this->ownerRecord->questions()->open()->exists())
                    ->action(fn () => $this->askNext()),
                Action::make('addFromBank')
                    ->authorize($canUpdate)
                    ->label('Add from question bank')
                    ->icon(Heroicon::OutlinedPlus)
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalSubmitActionLabel('Add')
                    ->schema(fn () => QuestionFields::bank($this->ownerRecord))
                    ->action(function (array $data): void {
                        $added = $this->ownerRecord->addQuestions(Arr::flatten($data['questions'] ?? []));
                        $this->dispatch('profile-updated');

                        Notification::make()->title("{$added} question(s) added")->success()->send();
                    }),
                CreateAction::make()
                    ->authorize($canUpdate)
                    ->label('Write a question')
                    ->color('gray')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->after(fn () => $this->dispatch('profile-updated')),
            ])
            ->recordAction('view')
            ->recordActions([
                $this->answerAction(),
                $this->clarifyAction(),
                $this->markAnsweredAction(),
                ActionGroup::make([
                    ViewAction::make()->label('Answers and follow-ups')->slideOver()->schema(fn () => static::details()),
                    $this->addRequirementAction(),
                    EditAction::make()->modalDescription('This changes the question for this lead only, not in the question bank.')
                        ->after(fn () => $this->dispatch('profile-updated')),
                    DeleteAction::make()->after(fn () => $this->dispatch('profile-updated')),
                ]),
            ]);
    }

    private function answerAction(): Action
    {
        return Action::make('answer')
            ->authorize('update')
            ->label('Answer')
            ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (LeadQuestion $record) => $record->text)
            ->modalDescription(fn (LeadQuestion $record) => $record->purpose)
            ->modalSubmitActionLabel('Save')
            ->extraModalFooterActions(fn (Action $action) => [
                $action->makeModalSubmitAction('saveAndNext', ['next' => true])->label('Save and next'),
            ])
            ->fillForm(fn (LeadQuestion $record) => [
                'status' => $record->status === QuestionStatus::NotAsked ? null : $record->status->value,
                'follow_ups' => [],
                'answered_at' => now(),
            ])
            ->schema(fn (LeadQuestion $record) => QuestionFields::answer($record))
            ->action(function (LeadQuestion $record, array $data, array $arguments): void {
                $record->recordAnswer(
                    status: QuestionStatus::from($data['status']),
                    answer: $data['answer'] ?? null,
                    replies: $data['replies'] ?? [],
                    followUps: array_column($data['follow_ups'] ?? [], 'question'),
                    notes: $data['notes'] ?? null,
                    at: filled($data['answered_at'] ?? null) ? Carbon::parse($data['answered_at']) : null,
                    activityId: $data['activity_id'] ?? null,
                );
                $this->dispatch('profile-updated');

                if ($arguments['next'] ?? false) {
                    $this->askNext($record);
                } else {
                    Notification::make()->title('Answer saved')->success()->send();
                }
            });
    }

    /** Also changes or removes follow-up questions that have no answer yet. */
    private function clarifyAction(): Action
    {
        return Action::make('clarify')
            ->authorize('update')
            ->label(fn (LeadQuestion $record) => $record->status === QuestionStatus::NeedsClarification ? 'Follow-ups' : 'Needs clarification')
            ->icon(Heroicon::OutlinedQuestionMarkCircle)
            ->color('warning')
            ->labeledFrom('md')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (LeadQuestion $record) => $record->text)
            ->modalDescription(fn (LeadQuestion $record) => ($answer = $record->answers->first()) ? "Original answer: {$answer->answer}" : 'No answer yet.')
            ->modalSubmitActionLabel('Save as needs clarification')
            ->fillForm(function (LeadQuestion $record): array {
                $open = $record->openFollowUps();

                return [
                    'shown' => $open->modelKeys(),
                    'follow_ups' => $open->map(fn (LeadQuestionAnswer $followUp) => ['id' => $followUp->id, 'question' => $followUp->clarification])->all()
                        ?: [['id' => null, 'question' => null]],
                ];
            })
            ->schema([Hidden::make('shown'), QuestionFields::followUps()])
            ->action(function (LeadQuestion $record, array $data): void {
                $record->requestClarification($data['follow_ups'] ?? [], $data['shown'] ?? []);
                $this->dispatch('profile-updated');

                Notification::make()->title('Marked as needs clarification')->success()->send();
            });
    }

    private function markAnsweredAction(): Action
    {
        return Action::make('markAnswered')
            ->authorize('update')
            ->label('Mark answered')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->labeledFrom('md')
            ->visible(fn (LeadQuestion $record) => $record->status === QuestionStatus::NeedsClarification && $record->hasAnswer())
            ->requiresConfirmation()
            ->modalDescription(fn (LeadQuestion $record) => ($open = $record->openFollowUps()->count())
                ? "{$open} ".Str::plural('follow-up', $open).' without an answer will stay in the history. Do we know enough?'
                : 'Do we know enough? All answers stay in the history.')
            ->action(function (LeadQuestion $record): void {
                $record->recordAnswer(QuestionStatus::Answered);
                $this->dispatch('profile-updated');

                Notification::make()->title('Marked as answered')->success()->send();
            });
    }

    private static function clarificationHint(LeadQuestion $question): string
    {
        return match (true) {
            $question->openFollowUps()->isNotEmpty() => 'To clarify: '.$question->openFollowUps()->implode('clarification', '; '),
            $question->followUps->isNotEmpty() => 'All follow-ups are answered. Mark it as answered if we know enough.',
            default => 'Write down what we still need to ask.',
        };
    }

    /** Turns what the lead answered into a requirement that remembers the question. */
    private function addRequirementAction(): Action
    {
        return Action::make('addRequirement')
            ->authorize('update')
            ->label('Add as requirement')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->visible(fn (LeadQuestion $record) => $record->answers->isNotEmpty())
            ->modalSubmitActionLabel('Add')
            ->fillForm(fn (LeadQuestion $record) => [
                'description' => $record->answers->first()->answer,
                'priority' => Priority::Medium->value,
                'status' => RequirementStatus::New->value,
            ])
            ->schema(fn () => [Grid::make(2)->schema(BusinessFields::requirement($this->ownerRecord))])
            ->action(function (LeadQuestion $record, array $data): void {
                $this->ownerRecord->requirements()->create([
                    ...$data,
                    'activity_id' => $record->answers->first()->activity_id,
                    'lead_question_id' => $record->id,
                ]);
                $this->dispatch('profile-updated');

                Notification::make()->title('Requirement added')->success()->send();
            });
    }

    /** Opens the next question of this list that still needs an answer; after the last one it starts again at the top. */
    private function askNext(?LeadQuestion $after = null): void
    {
        $open = $this->getFilteredTableQuery()->reorder()->open()->orderBy('position')->orderBy('id')->get(['id', 'position']);

        $next = $after
            ? $open->first(fn (LeadQuestion $question) => [$question->position, $question->id] > [$after->position, $after->id])
                ?? $open->first(fn (LeadQuestion $question) => $question->isNot($after))
            : $open->first();

        if ($next) {
            $this->replaceMountedAction('answer', context: ['table' => true, 'recordKey' => (string) $next->getKey()]);
        } else {
            Notification::make()->title('No more open questions in this list')->success()->send();
        }
    }

    private function isFiltered(): bool
    {
        return filled($this->tableFilters['category']['value'] ?? null) || filled($this->tableSearch);
    }

    /** @return array<int, Component> */
    private static function details(): array
    {
        $text = fn (string $field) => TextEntry::make($field)->columnSpanFull()
            ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state))));

        return [
            $text('text')->label('Question')->weight('bold'),
            $text('purpose')->label('Why we ask')->visible(fn (LeadQuestion $record) => filled($record->purpose)),
            TextEntry::make('status')->badge(),
            RepeatableEntry::make('answers')->label(fn (LeadQuestion $record) => $record->answers->count() > 1 ? 'Original answer and corrections, newest first' : 'Original answer')
                ->placeholder('No answer yet')->columns(2)->schema([
                    $text('answer')->hiddenLabel(),
                    ...static::answerDetails($text),
                ]),
            RepeatableEntry::make('followUps')->label('Follow-up questions')->columns(2)
                ->visible(fn (LeadQuestion $record) => $record->followUps->isNotEmpty())
                ->schema([
                    $text('clarification')->hiddenLabel()->weight('bold'),
                    $text('answer')->hiddenLabel()->placeholder('Not answered yet'),
                    ...static::answerDetails($text),
                ]),
        ];
    }

    /** @return array<int, Component> */
    private static function answerDetails(Closure $text): array
    {
        return [
            $text('notes')->label('Internal notes')->visible(fn (LeadQuestionAnswer $record) => filled($record->notes)),
            TextEntry::make('answered_at')->hiddenLabel()->dateTime('d M Y, h:i A')->color('gray')
                ->visible(fn (LeadQuestionAnswer $record) => (bool) $record->answered_at),
            TextEntry::make('user.name')->hiddenLabel()->placeholder('System')->color('gray')
                ->prefix(fn (LeadQuestionAnswer $record) => $record->answered_at ? 'By ' : 'Asked by '),
            TextEntry::make('interaction_title')->label('Related interaction')->columnSpanFull()
                ->state(fn (LeadQuestionAnswer $record) => $record->interaction
                    ? $record->interaction->happened_at->format('d M Y').' · '.$record->interaction->title()
                    : null)
                ->visible(fn (LeadQuestionAnswer $record) => (bool) $record->interaction),
        ];
    }
}
