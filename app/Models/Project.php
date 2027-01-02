<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\PaymentRequestStatus;
use App\Enums\ProjectStatus;
use App\Models\Concerns\Selectable;
use App\Support\DocumentNumber;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'code', 'client_id', 'name', 'type', 'status', 'start_date', 'expected_delivery_date', 'completed_date',
    'total_value', 'assigned_to', 'team', 'description', 'notes',
])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    use Selectable;

    /** Suggestions for the "type" field; any free text is allowed. */
    public const TYPES = [
        'Website', 'Web Application', 'E-commerce', 'Management System', 'Mobile App',
        'Software', 'UI/UX Design', 'Maintenance', 'Hosting & Domain', 'Other',
    ];

    /** Start of the timeline entry that reveals the project value. */
    public const VALUE_UPDATED = 'Project value updated to ';

    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
            'start_date' => 'date',
            'expected_delivery_date' => 'date',
            'completed_date' => 'date',
            'total_value' => 'decimal:2',
            'amount_received' => 'decimal:2',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** The lead this project was converted from, if any. */
    public function lead(): HasOne
    {
        return $this->hasOne(Lead::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class);
    }

    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /**
     * Employees see the projects assigned to them and those of their own clients; admins see all.
     *
     * @param  Builder<Project>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->where(fn (Builder $q) => $q->where($this->qualifyColumn('assigned_to'), $user->id)
                ->orWhereHas('client', fn (Builder $client) => $client->visibleTo($user)));
        }
    }

    /**
     * The counts and amounts of all projects in the query, in a single row. Cancelled projects are not owed or worth anything.
     *
     * @param  Builder<Project>  $query
     */
    public function scopeSelectTotals(Builder $query): void
    {
        $active = array_column(ProjectStatus::active(), 'value');
        $cancelled = ProjectStatus::Cancelled->value;

        $query->selectRaw('count(*) as projects_count')
            ->selectRaw('sum(case when status in ('.implode(', ', array_fill(0, count($active), '?')).') then 1 else 0 end) as active_count', $active)
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as completed_count', [ProjectStatus::Completed->value])
            ->selectRaw('sum(case when status <> ? then total_value else 0 end) as value_sum', [$cancelled])
            ->selectRaw('sum(amount_received) as received_sum')
            ->selectRaw('sum(case when status <> ? and total_value > amount_received then total_value - amount_received else 0 end) as outstanding_sum', [$cancelled]);
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->assigned_to === $user->id || (bool) $this->client?->isVisibleTo($user);
    }

    public function outstanding(): float
    {
        return max(0, (float) $this->total_value - (float) $this->amount_received);
    }

    /** Amount of open payment requests whose due date has passed. */
    public function overdueAmount(): float
    {
        return (float) $this->paymentRequests
            ->filter(fn (PaymentRequest $request) => $request->isOverdue())
            ->sum(fn (PaymentRequest $request) => $request->balance());
    }

    public function recalculateReceived(): void
    {
        // Write straight to the database: this instance may already hold a stale value,
        // in which case dirty-checking would silently skip the save.
        $received = (float) $this->payments()->sum('amount');
        static::whereKey($this->getKey())->update(['amount_received' => $received]);

        $this->forceFill(['amount_received' => $received])->syncOriginalAttribute('amount_received');
    }

    /** Folder on the private disk holding this project's files. */
    public function storageFolder(): string
    {
        return 'projects/'.$this->code;
    }

    public function label(): string
    {
        return "{$this->code} — {$this->name}";
    }

    protected static function booted(): void
    {
        // Conversations and their attachments belong to the client, so they outlive the project.
        static::deleting(function (Project $project) {
            $project->documents()->whereNotNull('activity_id')->update(['project_id' => null]);
            $project->activities()->whereIn('type', array_keys(ActivityType::manual()))->update(['project_id' => null]);
        });

        static::creating(function (Project $project) {
            $project->code ??= DocumentNumber::next(DocumentNumber::PROJECT);
            $project->status ??= ProjectStatus::Lead;
        });

        static::created(fn (Project $project) => Activity::log(
            "Project {$project->code} created ({$project->name})",
            ActivityType::System,
            project: $project,
        ));

        static::updating(function (Project $project) {
            if ($project->isDirty('status') && $project->status === ProjectStatus::Completed && ! $project->completed_date) {
                $project->completed_date = now();
            }
        });

        static::updated(function (Project $project) {
            if ($project->wasChanged('status')) {
                /** @var ProjectStatus|null $from */
                $from = $project->getOriginal('status');

                Activity::log(
                    'Status changed'.($from ? " from {$from->getLabel()}" : '')." to {$project->status->getLabel()}",
                    ActivityType::Status,
                    project: $project,
                );

                $project->lead?->followProjectStatus($project->status);
            }

            if ($project->wasChanged('total_value')) {
                Activity::log(self::VALUE_UPDATED.taka($project->total_value), ActivityType::System, project: $project);
            }
        });
    }

    /** Open (unpaid, not cancelled) payment requests. */
    public function openPaymentRequests(): HasMany
    {
        return $this->paymentRequests()->whereIn('status', PaymentRequestStatus::open());
    }
}
