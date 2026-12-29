<?php

namespace App\Filament\Forms;

use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\LeadQuestionAnswer;
use App\Models\Question;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;

/** Form fields for the question bank and for the questions prepared for a lead. */
class QuestionFields
{
    /** @return array<int, Component> */
    public static function question(): array
    {
        return [
            Textarea::make('text')->label('Question')->placeholder('e.g. How do you calculate waste?')->required()->rows(2)->maxLength(2000),
            Select::make('category')->options(QuestionCategory::class)->default(QuestionCategory::General)->required()->native(false),
            Textarea::make('purpose')->label('Why we ask')->placeholder('Optional, for your team')->rows(2)->maxLength(2000),
        ];
    }

    /** Active bank questions the lead does not have yet, by category. @return array<int, Component> */
    public static function bank(Lead $lead): array
    {
        $questions = Question::active()->whereNotIn('id', $lead->questions()->whereNotNull('question_id')->select('question_id'))
            ->orderBy('id')->get()->groupBy(fn (Question $question) => $question->category->value);

        if ($questions->isEmpty()) {
            return [Text::make('This lead already has every question of the question bank.')];
        }

        return collect(QuestionCategory::cases())
            ->filter(fn (QuestionCategory $category) => $questions->has($category->value))
            ->map(fn (QuestionCategory $category) => Section::make($category->getLabel())->compact()->collapsible()->schema([
                CheckboxList::make("questions.{$category->value}")->hiddenLabel()->bulkToggleable()
                    ->options($questions[$category->value]->pluck('text', 'id'))
                    ->descriptions($questions[$category->value]->pluck('purpose', 'id')->filter()),
            ]))
            ->values()->all();
    }

    /** @return array<int, Component> */
    public static function answer(LeadQuestion $question): array
    {
        $original = $question->answers->first();
        $is = fn (Get $get, QuestionStatus $status) => in_array($get('status'), [$status, $status->value], true);
        $discussed = fn (Get $get) => ! $is($get, QuestionStatus::NotAsked) && ! $is($get, QuestionStatus::NotApplicable);
        $answer = Textarea::make('answer')->rows(4)->maxLength(10000);

        return [
            ...($original ? [Text::make("Original answer: {$original->answer}")] : [
                $answer->label('Answer')->autofocus()->visible($discussed)
                    ->required(fn (Get $get) => $is($get, QuestionStatus::Answered) && ! $question->hasAnswer()),
            ]),
            ...$question->openFollowUps()->map(fn (LeadQuestionAnswer $followUp) => Textarea::make("replies.{$followUp->id}")
                ->label("Follow-up: {$followUp->clarification}")->placeholder('Leave empty if you do not know yet')
                ->rows(2)->maxLength(10000)->visible($discussed)),
            ToggleButtons::make('status')->label('Status')->required()->live()->inline()
                ->options(static::statuses($question))
                ->colors(static::statuses($question)->map(fn (string $label, string $status) => QuestionStatus::from($status)->getColor())),
            static::followUps()->visible(fn (Get $get) => $is($get, QuestionStatus::NeedsClarification)),
            Section::make($original ? 'Correct the original answer, notes, date and interaction' : 'Notes, date and interaction')
                ->compact()->collapsible()->collapsed()->visible($discussed)
                ->schema([
                    ...($original ? [$answer->label('Corrected answer')->helperText('The original answer stays in the history.')] : []),
                    Textarea::make('notes')->label('Internal notes')->rows(2)->maxLength(10000),
                    DateTimePicker::make('answered_at')->label('Answered on')->required()->native(false)->seconds(false)
                        ->displayFormat('d M Y, h:i A')->maxDate(now()->endOfDay()),
                    BusinessFields::interactionSelect($question->lead)->label('Related interaction'),
                ]),
        ];
    }

    /** What we still have to ask about a question. */
    public static function followUps(): Repeater
    {
        return Repeater::make('follow_ups')->label('What do we still need to ask?')
            ->helperText('You can save now and write the follow-up questions later.')
            ->addActionLabel('Add another follow-up')
            ->reorderable(false)
            ->schema([
                Hidden::make('id'),
                Textarea::make('question')->hiddenLabel()->placeholder('e.g. Do you record leftover material?')->rows(1)->autosize()->maxLength(2000),
            ]);
    }

    /** A question with an answer has been asked. @return Collection<string, string> */
    private static function statuses(LeadQuestion $question): Collection
    {
        return collect(QuestionStatus::cases())
            ->reject(fn (QuestionStatus $status) => $status === QuestionStatus::NotAsked && $question->hasAnswer())
            ->mapWithKeys(fn (QuestionStatus $status) => [$status->value => $status->getLabel()]);
    }
}
