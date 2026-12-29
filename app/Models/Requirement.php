<?php

namespace App\Models;

use App\Enums\Priority;
use App\Enums\RequirementStatus;
use App\Models\Concerns\BelongsToBusiness;
use Database\Factories\RequirementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing the business needs, and who told us. */
#[Fillable([
    'client_id', 'lead_id', 'contact_id', 'activity_id', 'lead_question_id', 'title', 'description', 'category', 'priority', 'status', 'notes',
])]
class Requirement extends Model
{
    use BelongsToBusiness;

    /** @use HasFactory<RequirementFactory> */
    use HasFactory;

    /** Suggestions for the category; any free text is allowed. */
    public const CATEGORIES = [
        'Feature', 'Business rule', 'Inventory', 'Sales', 'Accounts', 'Reports', 'Automation', 'Integration', 'Design',
    ];

    protected $attributes = [
        'priority' => 'medium',
        'status' => 'new',
    ];

    protected function casts(): array
    {
        return [
            'priority' => Priority::class,
            'status' => RequirementStatus::class,
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** The conversation in which it came up. */
    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    /** The prepared question whose answer showed the need. */
    public function question(): BelongsTo
    {
        return $this->belongsTo(LeadQuestion::class, 'lead_question_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * What the business agreed to, whether or not it is built already.
     *
     * @param  Builder<Requirement>  $query
     */
    public function scopeConfirmed(Builder $query): void
    {
        $query->whereIn('status', [RequirementStatus::Confirmed, RequirementStatus::InProgress, RequirementStatus::Done]);
    }

    protected static function booted(): void
    {
        static::creating(fn (Requirement $requirement) => $requirement->created_by ??= auth()->id());
    }
}
