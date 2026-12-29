<?php

namespace App\Filament\Forms;

use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\Question;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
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
        $latest = $question->answers->first();
        $is = fn (Get $get, QuestionStatus $status) => in_array($get('status'), [$status, $status->value], true);

        return [
            ...($question->clarification ? [Text::make("To clarify: {$question->clarification}")->color('warning')] : []),
            ...($latest ? [Text::make("Current answer: {$latest->answer}")] : []),
            ToggleButtons::make('status')->label('Result')->required()->live()->inline()
                ->options(static::statuses($question))
                ->colors(static::statuses($question)->map(fn (string $label, string $status) => QuestionStatus::from($status)->getColor())),
            Textarea::make('answer')->label($latest ? 'New answer' : 'Answer')->rows(4)->maxLength(10000)->autofocus()
                // Closing a clarification without writing down the result would lose it.
                ->required(fn (Get $get) => $is($get, QuestionStatus::Answered) && (! $latest || $question->clarification))
                ->helperText($latest ? 'The current answer stays in the history.' : null)
                ->visible(fn (Get $get) => $is($get, QuestionStatus::Answered) || $is($get, QuestionStatus::NeedsClarification)),
            Textarea::make('clarification')->label('What do we still need to ask?')->rows(2)->maxLength(2000)->required()
                ->visible(fn (Get $get) => $is($get, QuestionStatus::NeedsClarification)),
            Section::make('Notes, date and interaction')->compact()->collapsible()->collapsed()
                ->visible(fn (Get $get) => $is($get, QuestionStatus::Answered) || $is($get, QuestionStatus::NeedsClarification))
                ->schema([
                    Textarea::make('notes')->label('Internal notes')->rows(2)->maxLength(10000),
                    DateTimePicker::make('answered_at')->label('Answered on')->required()->native(false)->seconds(false)
                        ->displayFormat('d M Y, h:i A')->maxDate(now()->endOfDay()),
                    BusinessFields::interactionSelect($question->lead)->label('Related interaction'),
                ]),
        ];
    }

    /** A question with an answer has been asked. @return Collection<string, string> */
    private static function statuses(LeadQuestion $question): Collection
    {
        return collect(QuestionStatus::cases())
            ->reject(fn (QuestionStatus $status) => $status === QuestionStatus::NotAsked && $question->answers->isNotEmpty())
            ->mapWithKeys(fn (QuestionStatus $status) => [$status->value => $status->getLabel()]);
    }
}
