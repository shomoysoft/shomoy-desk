<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\ActivityType;
use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use App\Filament\Actions\InteractionActions;
use App\Filament\Actions\LeadActions;
use App\Filament\Forms\BusinessFields;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\LeadQuestion;
use App\Models\LeadQuestionAnswer;
use App\Models\Question;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentView;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Open during a meeting, mostly a phone call: the question bank with room for each answer, the notes and the next date.
 *
 * An answer is saved as soon as the user leaves its box, so nothing is lost when the call is cut off.
 *
 * @property-read Schema $form
 */
class CallLead extends Page
{
    use HasUnsavedDataChangesAlert;
    use InteractsWithRecord;

    private const MAX_LENGTH = 10000;

    protected static string $resource = LeadResource::class;

    protected static ?string $breadcrumb = 'Meeting';

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** Answers written during this call. @var array<string, int> Question key => answer id */
    #[Locked]
    public array $answerIds = [];

    /** The scheduled meeting this may be. */
    #[Locked]
    public ?int $planId = null;

    /** @param  array<string, mixed>  $parameters */
    public static function canAccess(array $parameters = []): bool
    {
        return isset($parameters['record']) && auth()->user()->can('update', $parameters['record']);
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->planId = $this->record->nextSchedule?->id;
        $primary = array_filter([$this->record->primary_contact_id]);
        // A plan for another day is probably not this call.
        $isPlanned = (bool) $this->record->nextSchedule?->happened_at->lte(now()->endOfDay());

        $this->form->fill([
            'type' => ActivityType::Call->value,
            'talked_to' => ($isPlanned ? $this->record->nextSchedule->contacts->modelKeys() : []) ?: $primary,
            'plan_done' => $isPlanned,
            'contact_ids' => $primary,
            'method' => ActivityType::Call->value,
            'answers' => $this->questions()->map(fn (Question|LeadQuestion $question) => $question instanceof LeadQuestion ? $question->answers->first()?->answer : null)->all(),
        ]);
        $this->rememberData();
    }

    protected function hasUnsavedDataChangesAlert(): bool
    {
        return true;
    }

    public function getTitle(): string
    {
        return "Meeting with {$this->getRecord()->businessName()}";
    }

    protected function getHeaderActions(): array
    {
        $phone = $this->getRecord()->phone;

        return [
            Action::make('dial')->label($phone)->icon(Heroicon::OutlinedPhone)->color('success')
                ->visible(filled($phone))->url("tel:{$phone}"),
            LeadActions::whatsappChat(),
            InteractionActions::noAnswer()->after(fn () => $this->leave()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('finish')
                ->footer([
                    Actions::make([
                        Action::make('finish')->label('Finish and save')->submit('finish')->keyBindings(['mod+s']),
                    ]),
                ]),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(['lg' => 3])->components([
            Group::make($this->questionSections())->columnSpan(['lg' => 2]),
            Group::make([
                Section::make('What they need')->compact()->schema([
                    TextEntry::make('people')->label('Contacts')->listWithLineBreaks()->state($this->people())->placeholder('—'),
                    TextEntry::make('services')->label('Service they need')->badge()->state($this->getRecord()->services())->placeholder('Not known yet'),
                    TextEntry::make('solution')->label('Details')->state($this->getRecord()->solution_needed)->visible(filled($this->getRecord()->solution_needed)),
                ]),
                Section::make('Meeting notes')->compact()->schema([
                    Select::make('type')->label('How')->options(ActivityType::interactions())->required()->native(false),
                    BusinessFields::people($this->getRecord(), 'talked_to'),
                    Textarea::make('notes')->placeholder('Anything else they said')->rows(5)->maxLength(self::MAX_LENGTH)
                        ->required(fn () => $this->answerIds === [])
                        ->validationMessages(['required' => 'Write a note or answer at least one question.']),
                    Toggle::make('plan_done')
                        ->label(fn () => 'This is the meeting scheduled for '.$this->plan()?->happened_at->format('d M Y, h:i A'))
                        ->visible(fn () => (bool) $this->plan()),
                ]),
                Section::make('Next meeting')->description('Leave the date empty if nothing was agreed.')->compact()->schema([
                    Grid::make(2)->schema(BusinessFields::schedule($this->getRecord(), optional: true)),
                ]),
            ]),
        ]);
    }

    /** Saves the notes, in the scheduled meeting if this was one, with the answers given during it. */
    public function finish(): void
    {
        $data = $this->form->getState();
        $count = count($this->answerIds);

        DB::transaction(function () use ($data, $count) {
            $lead = $this->getRecord();
            $notes = $data['notes'] ?: "{$count} ".($count === 1 ? 'question' : 'questions').' answered';
            $plan = ($data['plan_done'] ?? false) ? $this->plan() : null;
            $call = $plan
                ? $plan->completeWithNotes(ActivityType::from($data['type']), $notes, now())
                : $lead->recordInteraction(['type' => $data['type'], 'description' => $notes]);
            $call->setContacts($data['talked_to'] ?? []);
            LeadQuestionAnswer::whereKey($this->answerIds)->update(['activity_id' => $call->id]);

            if (filled($data['date'])) {
                $lead->planSchedule(...BusinessFields::plannedValues($data));
            }
        });

        Notification::make()->title('Meeting notes saved')->success()->send();
        $this->leave();
    }

    /** Back to the lead, without a warning about unsaved changes. */
    private function leave(): void
    {
        $this->rememberData();
        $url = LeadResource::getUrl('view', ['record' => $this->getRecord()]);
        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
    }

    private function saveAnswer(string $key, ?string $text): void
    {
        $question = $this->questions()->get($key);
        $text = trim($text ?? '');

        // An empty box of a question that was never answered has nothing to save.
        if (! $question || ($text === '' && $question instanceof Question)) {
            return;
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            Notification::make()->title('This answer is too long and was not saved.')->danger()->send();

            return;
        }

        DB::transaction(function () use ($key, $question, $text) {
            // The first answer copies the question to the lead, so changing the bank later does not change what was asked.
            $asked = $question instanceof LeadQuestion ? $question : $this->getRecord()->questions()->create([
                'question_id' => $question->id,
                ...$question->only(['text', 'category', 'purpose']),
            ]);
            $written = isset($this->answerIds[$key]) ? $asked->answers()->find($this->answerIds[$key]) : null;

            if ($text === '') {
                // Only what was typed during this call can be taken back.
                if ($written) {
                    $written->delete();
                    unset($this->answerIds[$key]);
                    $asked->update(['status' => $asked->answers()->exists() ? QuestionStatus::Answered : QuestionStatus::NotAsked]);
                }
            } elseif ($written) {
                $written->update(['answer' => $text]);
            } elseif ($text !== $asked->answers->first()?->answer) {
                $asked->recordAnswer(QuestionStatus::Answered, $text);
                $this->answerIds[$key] = $asked->answers()->value('id');
            }
        });
    }

    /** Everyone who may be on the phone, the primary contact first. @return array<int, string> */
    private function people(): array
    {
        $lead = $this->getRecord();

        return $lead->contacts()->active()->orderBy('id')->get()
            ->sortByDesc(fn (Contact $contact) => $contact->id === $lead->primary_contact_id)
            ->map(fn (Contact $contact) => implode(' – ', array_filter([$contact->label(), $contact->phone ?: $contact->whatsapp])))
            ->values()->all();
    }

    /** @return array<int, Component> */
    private function questionSections(): array
    {
        $groups = $this->questions()->groupBy(fn (Question|LeadQuestion $question) => $question->category->value, preserveKeys: true);

        if ($groups->isEmpty()) {
            return [Section::make('Questions')->description('The question bank is empty. An admin can add questions under "Question Bank".')];
        }

        return collect(QuestionCategory::cases())
            ->filter(fn (QuestionCategory $category) => $groups->has($category->value))
            ->map(fn (QuestionCategory $category) => Section::make($category->getLabel())->compact()->collapsible()->schema(
                $groups[$category->value]->map(fn (Question|LeadQuestion $question, string $key) => $this->answerField($key, $question))->values()->all(),
            ))
            ->values()->all();
    }

    private function answerField(string $key, Question|LeadQuestion $question): Textarea
    {
        $open = $question instanceof LeadQuestion ? $question->openFollowUps()->implode('clarification', '; ') : '';

        return Textarea::make("answers.{$key}")
            ->label($question->text)
            ->helperText($open ? "Also ask: {$open}" : $question->purpose)
            ->placeholder('Write the answer')
            ->hint(fn () => isset($this->answerIds[$key]) ? 'Saved' : null)
            ->hintColor('success')
            ->rows(2)->autosize()->maxLength(self::MAX_LENGTH)
            ->live(onBlur: true)
            ->afterStateUpdated(fn (?string $state) => $this->saveAnswer($key, $state));
    }

    /**
     * The active question bank and what was prepared for this lead only. A question keeps its key once it is answered.
     *
     * @return Collection<string, Question|LeadQuestion>
     */
    private function questions(): Collection
    {
        $asked = $this->getRecord()->questions()->with(['answers', 'followUps'])->get()
            ->keyBy(fn (LeadQuestion $question) => $question->question_id ? "bank_{$question->question_id}" : "own_{$question->id}");

        return Question::active()->orderBy('id')->get()->toBase()
            ->keyBy(fn (Question $question) => "bank_{$question->id}")
            ->merge($asked);
    }

    /** Null once someone else has completed or cancelled it. */
    private function plan(): ?Activity
    {
        return $this->planId ? $this->getRecord()->activities()->planned()->find($this->planId) : null;
    }
}
