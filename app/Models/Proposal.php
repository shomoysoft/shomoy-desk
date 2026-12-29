<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Models\Concerns\FollowsProject;
use App\Support\DocumentNumber;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

#[Fillable([
    'project_id', 'title', 'package_name', 'issue_date', 'valid_until', 'timeline', 'payment_terms',
    'introduction', 'scope', 'items', 'discount', 'terms', 'status',
])]
class Proposal extends Model
{
    use FollowsProject, HasFactory;

    protected function casts(): array
    {
        return [
            'status' => ProposalStatus::class,
            'issue_date' => 'date',
            'valid_until' => 'date',
            'items' => 'array',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function document(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable');
    }

    public function subtotal(): float
    {
        return (float) collect($this->items ?? [])
            ->sum(fn (array $item) => (float) ($item['quantity'] ?? 1) * (float) ($item['unit_price'] ?? 0));
    }

    protected static function booted(): void
    {
        static::creating(function (Proposal $proposal) {
            $proposal->number ??= DocumentNumber::next(DocumentNumber::PROPOSAL);
            $proposal->status ??= ProposalStatus::Draft;
        });

        static::saving(function (Proposal $proposal) {
            $proposal->total = max(0, $proposal->subtotal() - (float) $proposal->discount);
        });

        static::created(fn (Proposal $proposal) => Activity::log(
            "Proposal {$proposal->number} created — ".taka($proposal->total),
            ActivityType::Proposal,
            project: $proposal->project,
        ));

        static::updated(function (Proposal $proposal) {
            if (! $proposal->wasChanged('status')) {
                return;
            }

            $project = $proposal->project;

            Activity::log(
                "Proposal {$proposal->number} marked as {$proposal->status->getLabel()}",
                ActivityType::Proposal,
                project: $project,
            );

            // Move the project forward along the sales pipeline.
            if ($proposal->status === ProposalStatus::Sent && $project->status === ProjectStatus::Lead) {
                $project->update(['status' => ProjectStatus::ProposalSent]);
            }

            if ($proposal->status === ProposalStatus::Accepted
                && in_array($project->status, [ProjectStatus::Lead, ProjectStatus::ProposalSent], true)) {
                $project->update([
                    'status' => ProjectStatus::Approved,
                    'total_value' => (float) $project->total_value > 0 ? $project->total_value : $proposal->total,
                ]);
            }
        });
    }
}
