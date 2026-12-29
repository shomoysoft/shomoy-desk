<?php

namespace App\Models;

use App\Enums\PermissionSection;
use App\Enums\Priority;
use App\Enums\TaskStatus;
use App\Models\Concerns\BelongsToBusiness;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something that needs to happen for a lead or client. The Activity model is the timeline. */
#[Fillable([
    'client_id', 'lead_id', 'contact_id', 'activity_id', 'title', 'description', 'assigned_to', 'due_at', 'priority', 'status',
    'completion_notes',
])]
class Task extends Model
{
    use BelongsToBusiness;

    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    /** Title of a follow-up planned without saying what to do. */
    public const FOLLOW_UP = 'Follow up';

    protected $attributes = [
        'priority' => 'medium',
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'completed_at' => 'datetime',
            'priority' => Priority::class,
            'status' => TaskStatus::class,
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** The conversation this came from. */
    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Employees see what is assigned to them and everything of the leads and clients they can open; admins see all.
     *
     * @param  Builder<Task>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $query->where(function (Builder $q) use ($user) {
            $q->where('assigned_to', $user->id);

            foreach (['lead' => PermissionSection::Leads, 'client' => PermissionSection::Clients] as $relation => $section) {
                if ($user->hasPermission($section)) {
                    $q->orWhereHas($relation, fn (Builder $business) => $business->visibleTo($user));
                }
            }
        });
    }

    /** @param  Builder<Task>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', TaskStatus::open());
    }

    /** @param  Builder<Task>  $query */
    public function scopeOverdue(Builder $query): void
    {
        $query->open()->where('due_at', '<', now());
    }

    /** @param  Builder<Task>  $query */
    public function scopeUpcoming(Builder $query): void
    {
        $query->open()->where('due_at', '>=', now());
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_at->isPast();
    }

    protected static function booted(): void
    {
        static::creating(fn (Task $task) => $task->created_by ??= auth()->id());

        static::saving(function (Task $task) {
            $task->completed_at = $task->status === TaskStatus::Completed ? ($task->completed_at ?? now()) : null;
        });

        static::updated(function (Task $task) {
            // Moving the reminder of a planned meeting moves the meeting.
            if ($task->wasChanged('due_at') && $task->activity_id && $task->status->isOpen()) {
                $meeting = $task->interaction()->planned()->first();

                if ($meeting?->happened_at->equalTo($task->getOriginal('due_at'))) {
                    $meeting->update(['happened_at' => $task->due_at]);
                }
            }

            if ($task->wasChanged('status') && $task->status === TaskStatus::Completed) {
                Activity::log("Task completed: {$task->title}", client: $task->client, lead: $task->lead);
            }
        });
    }
}
