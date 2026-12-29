<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\InteractionDirection;
use App\Enums\PermissionSection;
use App\Enums\TaskStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One entry in a lead, client or project timeline. The entries people write themselves are the interactions. */
#[Fillable([
    'client_id', 'project_id', 'lead_id', 'user_id', 'type', 'is_planned', 'direction', 'subject', 'agenda', 'description', 'client_notes', 'our_questions',
    'decisions', 'next_action', 'follow_up_date', 'happened_at',
])]
class Activity extends Model
{
    protected $attributes = [
        'is_planned' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
            'is_planned' => 'boolean',
            'direction' => InteractionDirection::class,
            'happened_at' => 'datetime',
            'follow_up_date' => 'date',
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

    /** The people who took part in the conversation. */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class);
    }

    /** The colleagues who took part, or will. */
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** The follow-up tasks that came out of the conversation. */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** The open tasks that remind of a planned meeting: those due when it starts. */
    public function reminders(): HasMany
    {
        return $this->tasks()->open()->where('due_at', $this->happened_at);
    }

    /** @param  Builder<Activity>  $query */
    public function scopePlanned(Builder $query): void
    {
        $query->where('is_planned', true);
    }

    /**
     * Leaves out meetings that are only planned.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->where('is_planned', false);
    }

    /** Where a meeting stands until its result is recorded. */
    public function plannedStatus(): ?string
    {
        return match (true) {
            ! $this->is_planned => null,
            $this->happened_at->isFuture() => 'Planned',
            default => 'Result missing',
        };
    }

    /** When a planned meeting took place, as far as we know: a result cannot lie in the future. */
    public function heldAt(): CarbonInterface
    {
        return $this->happened_at->isFuture() ? now() : $this->happened_at;
    }

    /** Take a planned meeting off the list, with its reminder. The timeline remembers that it was planned. */
    public function cancelMeeting(): void
    {
        DB::transaction(function () {
            $this->reminders()->get()->each->update(['status' => TaskStatus::Cancelled]);

            static::log(
                "Meeting cancelled: {$this->title()} (planned for {$this->happened_at->format('d M Y, h:i A')})",
                project: $this->project,
                client: $this->client,
                lead: $this->lead,
            );

            $this->delete();
        });
    }

    /** The subject, or the start of the notes when it was left empty. */
    public function title(): string
    {
        return $this->subject ?: Str::limit(Str::squish($this->description), 80);
    }

    /** @param  array<string, string>  $files  Path on the private disk => original file name */
    public function attachFiles(array $files): void
    {
        foreach ($files as $path => $name) {
            $this->attachments()->create([
                'client_id' => $this->client_id,
                'project_id' => $this->project_id,
                'lead_id' => $this->lead_id,
                'category' => DocumentCategory::ClientFile,
                'title' => mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 255),
                'file_path' => $path,
                'file_name' => $name,
            ]);
        }
    }

    /**
     * Leaves out entries about sections and amounts the user has no access to.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $hidden = collect([
            ActivityType::Proposal->value => PermissionSection::Proposals,
            ActivityType::Invoice->value => PermissionSection::PaymentRequests,
            ActivityType::Payment->value => PermissionSection::Payments,
        ])->reject(fn (PermissionSection $section) => $user->hasPermission($section))->keys();

        $query->whereNotIn('type', $hidden);

        if (! $user->canSeeMoney()) {
            $query->where('description', 'not like', Project::VALUE_UPDATED.'%');
        }

        // Without access to projects, a client's timeline keeps only what people wrote themselves.
        if (! $user->hasPermission(PermissionSection::Projects)) {
            $query->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereIn('type', array_keys(ActivityType::manual())));
        }
    }

    /** What the client said and what was agreed, for timelines that show one line per entry. */
    public function outcome(): ?string
    {
        return implode(' · ', array_filter([
            $this->plannedStatus(),
            $this->client_notes ? "Client: {$this->client_notes}" : null,
            $this->decisions ? "Agreed: {$this->decisions}" : null,
            $this->next_action ? "Next: {$this->next_action}" : null,
            $this->follow_up_date ? 'Follow-up: '.$this->follow_up_date->format('d M Y') : null,
        ])) ?: null;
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
        // The reminder moves along with the meeting.
        static::updated(function (Activity $activity) {
            if ($activity->is_planned && $activity->wasChanged('happened_at')) {
                $activity->tasks()->open()->where('due_at', $activity->getOriginal('happened_at'))->get()
                    ->each->update(['due_at' => $activity->happened_at]);
            }
        });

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
