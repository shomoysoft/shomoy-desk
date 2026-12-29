<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\InteractionDirection;
use App\Enums\PermissionSection;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** One entry in a lead, client or project timeline. The entries people write themselves are the interactions. */
#[Fillable([
    'client_id', 'project_id', 'lead_id', 'user_id', 'type', 'direction', 'subject', 'description', 'client_notes', 'our_questions',
    'decisions', 'next_action', 'follow_up_date', 'happened_at',
])]
class Activity extends Model
{
    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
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

    public function attachments(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** The follow-up activities that came out of the conversation. */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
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

        // Correcting the date on the latest conversation also moves the lead's follow-up.
        static::updated(function (Activity $activity) {
            if (! $activity->lead || ! $activity->wasChanged('follow_up_date')) {
                return;
            }

            if ($activity->lead->communications()->latest('happened_at')->latest('id')->first()?->is($activity)) {
                $activity->lead->update(['next_follow_up_date' => $activity->follow_up_date]);
            }
        });
    }
}
