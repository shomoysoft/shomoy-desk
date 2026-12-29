<?php

namespace App\Models;

use App\Enums\LeadStage;
use App\Enums\Priority;
use App\Enums\RequirementStatus;
use App\Models\Concerns\BelongsToBusiness;
use Database\Factories\RequirementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing the business needs, and who told us. */
#[Fillable([
    'client_id', 'lead_id', 'contact_id', 'activity_id', 'title', 'description', 'category', 'priority', 'status', 'notes',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected static function booted(): void
    {
        static::creating(fn (Requirement $requirement) => $requirement->created_by ??= auth()->id());

        // The first requirement moves an early lead forward, just like writing down the first need.
        static::created(function (Requirement $requirement) {
            $lead = $requirement->lead;

            if ($lead && $lead->stage->isBefore(LeadStage::RequirementsCollected) && ! $lead->hasRequirements() && $lead->requirements()->count() === 1) {
                $lead->update(['stage' => LeadStage::RequirementsCollected]);
            }
        });
    }
}
