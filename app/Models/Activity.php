<?php

namespace App\Models;

use App\Enums\ActivityType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One entry in a project / client timeline. */
#[Fillable(['client_id', 'project_id', 'lead_id', 'user_id', 'type', 'description', 'happened_at'])]
class Activity extends Model
{
    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
            'happened_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function log(
        string $description,
        ActivityType $type = ActivityType::System,
        ?Project $project = null,
        ?Client $client = null,
        ?CarbonInterface $at = null,
        ?Lead $lead = null,
    ): self {
        return static::create([
            'description' => $description,
            'type' => $type,
            'project_id' => $project?->id,
            'client_id' => $client?->id ?? $project?->client_id,
            'lead_id' => $lead?->id,
            'user_id' => auth()->id(),
            'happened_at' => $at ?? now(),
        ]);
    }

    protected static function booted(): void
    {
        static::creating(function (Activity $activity) {
            $activity->happened_at ??= now();
            $activity->user_id ??= auth()->id();

            // History of a converted lead also shows on its client and project.
            if ($activity->lead_id && ! $activity->client_id && ! $activity->project_id) {
                $activity->client_id = $activity->lead?->client_id;
                $activity->project_id = $activity->lead?->project_id;
            }

            if ($activity->project_id && ! $activity->client_id) {
                $activity->client_id = Project::whereKey($activity->project_id)->value('client_id');
            }
        });
    }
}
