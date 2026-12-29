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
use Illuminate\Support\Facades\DB;

/** A question prepared for one lead, with every answer we got. */
#[Fillable(['lead_id', 'question_id', 'text', 'category', 'purpose', 'position', 'status', 'clarification'])]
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

    /** Newest first; the first one counts. */
    public function answers(): HasMany
    {
        return $this->hasMany(LeadQuestionAnswer::class)->latest('answered_at')->latest('id');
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
     * Save what the lead said. Earlier answers are kept.
     *
     * An answer to an open clarification remembers what was asked.
     *
     * @param  string|null  $clarification  What we still need to ask, for the status "Needs Clarification"
     */
    public function recordAnswer(
        QuestionStatus $status,
        ?string $answer = null,
        ?string $clarification = null,
        ?string $notes = null,
        ?CarbonInterface $at = null,
        int|string|null $activityId = null,
    ): void {
        DB::transaction(function () use ($status, $answer, $clarification, $notes, $at, $activityId) {
            if (filled($answer)) {
                $this->answers()->create([
                    'activity_id' => $activityId,
                    'clarification' => $this->clarification,
                    'answer' => $answer,
                    'notes' => $notes,
                    'answered_at' => $at ?? now(),
                ]);
                $this->clarification = null;
            }

            if ($status === QuestionStatus::NeedsClarification) {
                $this->clarification = $clarification;
            }

            $this->status = $status;
            $this->save();
            $this->touch();
        });

        $this->unsetRelation('answers');
    }

    protected static function booted(): void
    {
        static::creating(function (LeadQuestion $question) {
            $question->created_by ??= auth()->id();
            $question->position ??= static::where('lead_id', $question->lead_id)->max('position') + 1;
        });
    }
}
