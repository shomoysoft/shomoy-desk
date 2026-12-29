<?php

namespace App\Models;

use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use Carbon\CarbonInterface;
use Database\Factories\LeadQuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** A question prepared for one lead, with every answer we got and what we asked again. */
#[Fillable(['lead_id', 'question_id', 'text', 'category', 'purpose', 'position', 'status'])]
class LeadQuestion extends Model
{
    /** @use HasFactory<LeadQuestionFactory> */
    use HasFactory;

    protected $attributes = [
        'category' => 'general',
        'status' => 'not_asked',
    ];

    /** Answering a question counts as working on the lead. */
    protected $touches = ['lead'];

    protected function casts(): array
    {
        return [
            'category' => QuestionCategory::class,
            'status' => QuestionStatus::class,
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Answers to the question itself, newest first. There are several only when an answer was corrected. */
    public function answers(): HasMany
    {
        return $this->hasMany(LeadQuestionAnswer::class)->whereNull('clarification')->latest('answered_at')->latest('id');
    }

    /** Follow-up questions with their own answers, in the order they were added. */
    public function followUps(): HasMany
    {
        return $this->hasMany(LeadQuestionAnswer::class)->whereNotNull('clarification')->oldest('id');
    }

    /** Follow-up questions that still wait for an answer. @return Collection<int, LeadQuestionAnswer> */
    public function openFollowUps(): Collection
    {
        return $this->followUps->whereNull('answer')->values();
    }

    /** Whether the lead told us anything, on the question itself or on a follow-up. */
    public function hasAnswer(): bool
    {
        return $this->answers->isNotEmpty() || $this->followUps->whereNotNull('answer')->isNotEmpty();
    }

    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->lead?->isVisibleTo($user);
    }

    /** @param  Builder<LeadQuestion>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', QuestionStatus::open());
    }

    /**
     * Save what the lead said. Earlier answers are kept, and follow-up questions get their own answer.
     *
     * @param  string|null  $answer  Answer to the question itself
     * @param  array<int, string|null>  $replies  Follow-up id => answer
     * @param  array<int, string|null>  $followUps  More to ask, for the status "Needs Clarification"
     */
    public function recordAnswer(
        QuestionStatus $status,
        ?string $answer = null,
        array $replies = [],
        array $followUps = [],
        ?string $notes = null,
        ?CarbonInterface $at = null,
        int|string|null $activityId = null,
    ): void {
        DB::transaction(function () use ($status, $answer, $replies, $followUps, $notes, $at, $activityId) {
            $details = ['activity_id' => $activityId, 'notes' => $notes, 'answered_at' => $at ?? now()];

            if (filled($answer)) {
                $this->answers()->create([...$details, 'answer' => $answer]);
                $details['notes'] = null;
            }

            $replies = array_filter($replies, filled(...));

            // Someone else may have answered one meanwhile; that answer stays.
            foreach ($this->followUps()->whereNull('answer')->whereKey(array_keys($replies))->lockForUpdate()->get() as $followUp) {
                $followUp->update([...$details, 'answer' => $replies[$followUp->id], 'user_id' => auth()->id() ?? $followUp->user_id]);
                $details['notes'] = null;
            }

            if ($status === QuestionStatus::NeedsClarification) {
                $this->addFollowUps($followUps);
            }

            $this->changeStatus($status);
        });
    }

    /**
     * Mark the question as unclear and save what we still have to ask, which may also be written down later.
     *
     * @param  array<int, array{id?: int|string|null, question?: string|null}>  $followUps  An empty question is left out
     * @param  array<int, int|string>  $shown  The open follow-ups the user could change; those missing from the list are removed
     */
    public function requestClarification(array $followUps = [], array $shown = []): void
    {
        DB::transaction(function () use ($followUps, $shown) {
            $texts = collect($followUps)->filter(fn (array $item) => filled($item['question'] ?? null));
            $changed = $texts->filter(fn (array $item) => filled($item['id'] ?? null))->pluck('question', 'id');

            // Only follow-ups of this question without an answer can be changed or removed.
            foreach ($this->followUps()->whereNull('answer')->whereKey($shown)->lockForUpdate()->get() as $followUp) {
                $changed->has($followUp->id)
                    ? $followUp->update(['clarification' => $changed[$followUp->id]])
                    : $followUp->delete();
            }

            $this->addFollowUps($texts->filter(fn (array $item) => blank($item['id'] ?? null))->pluck('question')->all());
            $this->changeStatus(QuestionStatus::NeedsClarification);
        });
    }

    /** @param  array<int, string|null>  $questions */
    private function addFollowUps(array $questions): void
    {
        foreach (array_filter($questions, filled(...)) as $question) {
            $this->followUps()->create(['clarification' => $question]);
        }
    }

    private function changeStatus(QuestionStatus $status): void
    {
        $this->status = $status;
        $this->save();
        $this->touch();
        $this->unsetRelation('answers')->unsetRelation('followUps');
    }

    protected static function booted(): void
    {
        static::creating(function (LeadQuestion $question) {
            $question->created_by ??= auth()->id();
            $question->position ??= static::where('lead_id', $question->lead_id)->max('position') + 1;
        });
    }
}
