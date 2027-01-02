<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\InteractionDirection;
use App\Enums\PermissionSection;
use App\Enums\ScheduleKind;
use App\Enums\ScheduleStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One entry in a lead, client or project timeline.
 *
 * The entries people write themselves are the interactions, shown as meetings. An entry with is_planned is a schedule:
 * a meeting with a status that has not taken place. What it is for is in "agenda", and its type is the way to get in
 * touch. It becomes an interaction once somebody writes the notes.
 */
#[Fillable([
    'client_id', 'project_id', 'lead_id', 'user_id', 'type', 'is_planned', 'schedule_kind', 'schedule_status', 'direction', 'subject', 'agenda',
    'description', 'client_notes', 'our_questions', 'decisions', 'next_action', 'follow_up_date', 'happened_at', 'reminded_at',
])]
class Activity extends Model
{
    /** How long before a meeting its reminder is sent. */
    public const REMINDER_MINUTES = 30;

    protected $attributes = [
        'is_planned' => false,
    ];

    protected function casts(): array
    {
        return [
            'type' => ActivityType::class,
            'is_planned' => 'boolean',
            'schedule_kind' => ScheduleKind::class,
            'schedule_status' => ScheduleStatus::class,
            'direction' => InteractionDirection::class,
            'happened_at' => 'datetime',
            'follow_up_date' => 'date',
            'reminded_at' => 'datetime',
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

    /** The people of the lead or client. What was planned on a lead that became a client belongs to both. @return Builder<Contact> */
    public function possibleContacts(): Builder
    {
        return Contact::query()->where(fn (Builder $query) => $query
            ->when($this->lead_id, fn (Builder $q) => $q->orWhere('lead_id', $this->lead_id))
            ->when($this->client_id, fn (Builder $q) => $q->orWhere('client_id', $this->client_id))
            ->when(! $this->lead_id && ! $this->client_id, fn (Builder $q) => $q->whereRaw('1 = 0')));
    }

    /** @param  array<int, int|string>  $contactIds  People of another business are left out */
    public function setContacts(array $contactIds): void
    {
        $this->contacts()->sync($this->possibleContacts()->whereKey($contactIds)->pluck('id'));
        $this->unsetRelation('contacts');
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

    /**
     * Planned contacts that still have to be completed, also when their time has passed.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopePlanned(Builder $query): void
    {
        $query->where('is_planned', true)->where('schedule_status', ScheduleStatus::Planned);
    }

    /**
     * Puts the meetings that still have to be completed above everything else.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopePendingFirst(Builder $query): void
    {
        $query->orderByRaw('case when is_planned = ? and schedule_status = ? then 0 else 1 end', [true, ScheduleStatus::Planned->value]);
    }

    /**
     * Meetings that start soon and nobody was reminded of yet.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeNeedsReminder(Builder $query): void
    {
        $query->planned()->whereNull('reminded_at')
            ->whereBetween('happened_at', [now()->startOfMinute(), now()->addMinutes(self::REMINDER_MINUTES)]);
    }

    /**
     * Leaves out all schedules.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->where('is_planned', false);
    }

    /**
     * Interactions in which we were in touch with the lead or client. An internal note is not one.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeContact(Builder $query): void
    {
        $query->held()->whereIn('type', ActivityType::contacts());
    }

    /**
     * Attempts nobody answered, since the last time we were in touch with the same lead or client.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeUnansweredSinceContact(Builder $query): void
    {
        $query->whereIn('activities.type', ActivityType::unanswered())
            ->whereNotExists(fn (QueryBuilder $contact) => $contact->from('activities as contact')
                ->where('contact.is_planned', false)
                ->whereIn('contact.type', ActivityType::contacts())
                ->whereColumn('contact.happened_at', '>=', 'activities.happened_at')
                ->where(fn (QueryBuilder $same) => $same->whereColumn('contact.lead_id', 'activities.lead_id')
                    ->orWhereColumn('contact.client_id', 'activities.client_id')));
    }

    /**
     * Entries of the leads and clients this user can open.
     *
     * @param  Builder<Activity>  $query
     */
    public function scopeOfBusinessesVisibleTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $q) use ($user) {
            $q->whereRaw('1 = 0');

            foreach (['lead' => PermissionSection::Leads, 'client' => PermissionSection::Clients] as $relation => $section) {
                if ($user->hasPermission($section)) {
                    $q->orWhereHas($relation, fn (Builder $business) => $business->visibleTo($user));
                }
            }
        });
    }

    public function isPending(): bool
    {
        return $this->is_planned && $this->schedule_status === ScheduleStatus::Planned;
    }

    /** The lead or client this user can open. What was planned on a lead that became a client belongs to both. */
    public function businessFor(User $user): Lead|Client|null
    {
        return collect([$this->lead, $this->client])->filter()
            ->first(fn (Lead|Client $business) => $user->can('view', $business));
    }

    /** Whoever the client or lead is assigned to, otherwise whoever scheduled the meeting. */
    public function personToRemind(): ?User
    {
        return collect([$this->client?->assignee, $this->lead?->assignee, $this->user])->filter()
            ->first(fn (User $user) => $user->is_active && $this->businessFor($user));
    }

    /** The meeting took place: the same entry now holds what was said, and counts as an interaction. */
    public function completeWithNotes(ActivityType $method, string $notes, ?CarbonInterface $at = null): self
    {
        return DB::transaction(function () use ($method, $notes, $at) {
            $schedule = static::query()->planned()->lockForUpdate()->find($this->getKey());

            // Someone else closed it meanwhile. The notes are kept as a separate entry.
            if (! $schedule) {
                return ($this->lead ?? $this->client)->recordInteraction(['type' => $method, 'description' => $notes], $this->contacts->modelKeys());
            }

            $schedule->update([
                'is_planned' => false,
                'schedule_status' => ScheduleStatus::Completed,
                'type' => $method,
                'description' => $notes,
                'happened_at' => $at ?? $schedule->happened_at->min(now()),
                'user_id' => auth()->id() ?? $schedule->user_id,
            ]);
            $this->refresh();

            if ($schedule->lead && ! $schedule->client_id) {
                $schedule->lead->update(['stage' => $schedule->lead->stage->afterTalking()]);
            }

            return $schedule;
        });
    }

    /** Complete or cancel it without notes. */
    public function closeSchedule(ScheduleStatus $status): void
    {
        // Someone else may have closed it meanwhile; that stays.
        static::query()->planned()->whereKey($this->getKey())->update(['schedule_status' => $status]);
        $this->refresh();
    }

    /**
     * Change the plan. The timeline remembers the earlier date.
     *
     * @param  array<int, int|string>|null  $contactIds  Null keeps the people
     */
    public function reschedule(ActivityType $method, CarbonInterface $at, ?string $note = null, ?array $contactIds = null): void
    {
        DB::transaction(function () use ($method, $at, $note, $contactIds) {
            $schedule = static::query()->planned()->lockForUpdate()->find($this->getKey());

            if (! $schedule) {
                return;
            }

            $before = $schedule->happened_at;
            $schedule->update(['schedule_kind' => ScheduleKind::forMethod($method), 'type' => $method, 'happened_at' => $at, 'agenda' => $note]);

            if ($contactIds !== null) {
                $schedule->setContacts($contactIds);
            }

            if (! $before->equalTo($at)) {
                $schedule->update(['reminded_at' => null]);
                static::log(
                    "{$schedule->title()} moved from {$before->format('d M Y, h:i A')} to {$at->format('d M Y, h:i A')}",
                    project: $schedule->project,
                    client: $schedule->client,
                    lead: $schedule->lead,
                );
            }
        });

        $this->refresh();
    }

    /** The title. When it was left empty, the way of contact of a plan or the start of the notes. */
    public function title(): string
    {
        return match (true) {
            filled($this->subject) => $this->subject,
            // A plan that was a task before has no way of contact.
            $this->is_planned => $this->type->methodLabel() ? $this->type->getLabel() : 'Planned meeting',
            default => Str::limit(Str::squish($this->description), 80),
        };
    }

    /** Everything that was written down, complete and without markup, to use outside this application. */
    public function plainText(): string
    {
        $kind = $this->is_planned ? "Meeting ({$this->schedule_status?->getLabel()})" : $this->type->getLabel();

        return collect([
            implode("\n", array_filter([$this->subject, "{$kind}, {$this->happened_at->format('d M Y, h:i A')}"])),
            $this->description,
            ...collect([
                'Agenda' => $this->agenda,
                'Questions and concerns of the client' => $this->client_notes,
                'Questions we asked' => $this->our_questions,
                'Decisions and agreements' => $this->decisions,
                'Next action' => $this->next_action,
            ])->filter()->map(fn (string $text, string $label) => "{$label}:\n{$text}")->values(),
        ])->filter()->implode("\n\n");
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
            $query->where(fn (Builder $q) => $q->whereNull('project_id')->orWhereIn('type', ActivityType::recorded()));
        }
    }

    /** What the client said and what was agreed, for timelines that show one line per entry. */
    public function outcome(): ?string
    {
        return implode(' · ', array_filter([
            $this->schedule_status?->getLabel(),
            $this->agenda,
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
    }
}
