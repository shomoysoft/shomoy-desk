<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer to a prepared question. Answers are added, never changed, so we can see what was said before.
 *
 * With a clarification it is a follow-up question, which waits for its answer until we get one.
 */
#[Fillable(['activity_id', 'user_id', 'clarification', 'answer', 'notes', 'answered_at'])]
class LeadQuestionAnswer extends Model
{
    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
        ];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(LeadQuestion::class, 'lead_question_id');
    }

    /** The conversation in which it was said. */
    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Whoever asked the follow-up question, and then whoever wrote down the answer. */
    protected static function booted(): void
    {
        static::creating(fn (LeadQuestionAnswer $answer) => $answer->user_id ??= auth()->id());
    }
}
