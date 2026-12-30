<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Enums\ProjectStatus;
use App\Enums\QuestionStatus;
use App\Enums\RequirementStatus;
use App\Enums\TaskStatus;
use App\Models\Concerns\IsBusiness;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/** Someone who may become a client: contact details, requirements and what happens next. */
#[Fillable([
    'name', 'phone', 'whatsapp', 'messenger_url', 'email', 'address', 'source', 'interest', 'stage', 'assigned_to',
    'business_name', 'business_type', 'website', 'business_overview', 'current_process', 'problems', 'solution_needed',
    'required_features', 'budget', 'deadline', 'observations', 'notes', 'lost_reason',
    'products_services', 'current_tools', 'business_rules', 'technical_notes',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory;

    use IsBusiness;

    /** What we learn about the business, with the label used on the profile and in summaries. */
    public const REQUIREMENTS = [
        'business_overview' => 'What the business does',
        'products_services' => 'Products and services',
        'current_process' => 'How they manage it now',
        'current_tools' => 'Software and tools they use',
        'problems' => 'Problems they are facing',
        'solution_needed' => 'Solution they need',
        'required_features' => 'Features they asked for',
        'business_rules' => 'Business rules and calculations',
        'budget' => 'Budget',
        'deadline' => 'Expected timeline',
        'technical_notes' => 'Technical notes',
        'observations' => 'Our observations and recommendations',
    ];

    /** The part of REQUIREMENTS that is only for our team. */
    public const TEAM_NOTES = ['technical_notes', 'observations'];

    /** Typed as text before requirements had their own list. Only leads that already have it still show it. */
    public const LEGACY = ['required_features'];

    /** Answers that are for us only and never go into a message to the lead. */
    private const INTERNAL = ['budget', ...self::TEAM_NOTES];

    /** Suggestions for the "interest" field; any free text is allowed. */
    public const SERVICES = [
        'Software Development', 'Web Application', 'Website', 'Mobile App', 'AI Solution', 'AI Automation', 'E-commerce',
    ];

    protected $attributes = [
        'source' => 'facebook',
        'stage' => 'new',
    ];

    protected function casts(): array
    {
        return [
            'source' => LeadSource::class,
            'stage' => LeadStage::class,
            'converted_at' => 'datetime',
        ];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** Colleagues who can also open this lead. */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /** The first thing to do, which may already be overdue. */
    public function nextTask(): HasOne
    {
        return $this->hasOne(Task::class)->ofMany(['due_at' => 'min', 'id' => 'min'], fn (Builder $query) => $query->open());
    }

    /** The last conversation or note that someone wrote down. */
    public function latestCommunication(): HasOne
    {
        return $this->hasOne(Activity::class)->ofMany(
            ['happened_at' => 'max', 'id' => 'max'],
            fn (Builder $query) => $query->held()->whereIn('type', array_keys(ActivityType::manual())),
        );
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Proposals of the project this lead was converted to. */
    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class, 'project_id', 'project_id');
    }

    /** The questions prepared for this lead, in the order to ask them. */
    public function questions(): HasMany
    {
        return $this->hasMany(LeadQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function documentRequests(): HasMany
    {
        return $this->hasMany(DocumentRequest::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Employees see only the leads assigned to them or shared with them; admins see all.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->where(fn (Builder $q) => $q->where($this->qualifyColumn('assigned_to'), $user->id)
                ->orWhereHas('participants', fn (Builder $participant) => $participant->whereKey($user->id)));
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->assigned_to === $user->id || $this->participants->contains($user);
    }

    /** @param  Builder<Lead>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('stage', LeadStage::open());
    }

    /**
     * Adds the first open task, and its date as next_task_at for sorting.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeWithNextTask(Builder $query): void
    {
        $query->with('nextTask.assignee')
            ->withMin(['tasks as next_task_at' => fn (Builder $task) => $task->open()], 'due_at')
            ->withCasts(['next_task_at' => 'datetime']);
    }

    /**
     * Open leads with a task due today, including the ones missed on earlier days.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeDueForFollowUp(Builder $query): void
    {
        $query->open()->whereHas('tasks', fn (Builder $task) => $task->open()->where('due_at', '<=', today()->endOfDay()));
    }

    /**
     * Open leads with nothing due yet and a task planned after today.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeUpcomingFollowUp(Builder $query): void
    {
        $query->open()
            ->whereHas('tasks', fn (Builder $task) => $task->open())
            ->whereDoesntHave('tasks', fn (Builder $task) => $task->open()->where('due_at', '<=', today()->endOfDay()));
    }

    /**
     * Open leads that would be forgotten, because nothing is planned.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeWithoutNextTask(Builder $query): void
    {
        $query->open()->whereDoesntHave('tasks', fn (Builder $task) => $task->open());
    }

    public function label(): string
    {
        return $this->business_name ? "{$this->name} ({$this->business_name})" : $this->name;
    }

    public static function contactColumns(): array
    {
        return ['name' => 'name', 'phone' => 'phone', 'whatsapp' => 'whatsapp', 'email' => 'email'];
    }

    public function businessName(): string
    {
        return $this->business_name ?: $this->name;
    }

    public function storageFolder(): string
    {
        return 'leads/'.$this->getKey();
    }

    public function isConverted(): bool
    {
        return $this->project_id !== null;
    }

    public function isFollowUpOverdue(): bool
    {
        return $this->stage->isOpen() && (bool) $this->nextTask?->isOverdue();
    }

    /** Move the next task to another day, or plan a follow-up when there is none. */
    public function rescheduleNextTask(CarbonInterface $date): void
    {
        $task = $this->nextTask()->first();

        if (! $task) {
            $this->planFollowUp($date, assignee: $this->assignee ?? auth()->user());
        } elseif (! $task->due_at->isSameDay($date)) {
            $task->update(['due_at' => $date->copy()->setTimeFrom($task->due_at)]);
        }

        $this->unsetRelation('nextTask');
    }

    /** @param  array<int, int|string>  $taskIds */
    public function completeTasks(array $taskIds): void
    {
        $this->tasks()->open()->whereKey($taskIds)->get()->each->update(['status' => TaskStatus::Completed]);
        $this->unsetRelation('nextTask');
    }

    /** Nothing is planned any more: planned meetings go too. */
    public function cancelOpenTasks(): void
    {
        $this->activities()->planned()->get()->each->cancelMeeting();
        $this->tasks()->open()->get()->each->update(['status' => TaskStatus::Cancelled]);
        $this->unsetRelation('nextTask');
    }

    /**
     * Give the lead to someone else, with a note in the conversation history for the new person.
     *
     * @param  bool  $moveTasks  The open tasks of the previous person go along
     * @param  bool  $keepAccess  The previous person can still open the lead
     */
    public function handOver(User $to, string $note, bool $moveTasks = true, bool $keepAccess = false): void
    {
        $from = $this->assignee;

        DB::transaction(function () use ($from, $to, $note, $moveTasks, $keepAccess) {
            $this->update(['assigned_to' => $to->id]);

            if ($from && $moveTasks) {
                $this->tasks()->open()->where('assigned_to', $from->id)->update(['assigned_to' => $to->id]);
            }

            if ($from && $keepAccess) {
                $this->participants()->syncWithoutDetaching([$from->id]);
            }

            $this->recordInteraction([
                'type' => ActivityType::Note,
                'subject' => 'Handed over '.($from ? "from {$from->name} " : '')."to {$to->name}",
                'description' => $note,
            ]);
        });

        $this->unsetRelation('assignee')->unsetRelation('participants')->unsetRelation('nextTask');
    }

    /** A plain follow-up that nobody has worked on does not stop a wrong lead from being deleted. */
    protected function tasksToKeep(): HasMany
    {
        return $this->tasks()->whereNot(fn (Builder $task) => $task
            ->where('title', Task::FOLLOW_UP)
            ->where('status', TaskStatus::Pending)
            ->whereNull('activity_id'));
    }

    /**
     * Record a conversation and move the lead to its next status. The next follow-up becomes a task.
     *
     * @param  array<string, mixed>  $details  More about the interaction: subject, direction, our_questions, decisions
     * @param  array<int, int|string>  $contactIds  Who took part
     * @param  array<string, string>  $files  Path on the private disk => original file name
     * @param  Activity|null  $meeting  The planned meeting this is the result of
     * @param  array<int, int|string>|null  $staffIds  Colleagues who took part; null leaves them as they are
     */
    public function logContact(
        ActivityType $type,
        string $summary,
        ?CarbonInterface $nextFollowUp = null,
        ?string $clientNotes = null,
        ?string $nextAction = null,
        ?LeadStage $stage = null,
        ?string $lostReason = null,
        ?CarbonInterface $at = null,
        array $details = [],
        array $contactIds = [],
        array $files = [],
        ?Activity $meeting = null,
        ?array $staffIds = null,
    ): void {
        $stage ??= $this->stage->afterTalking();

        DB::transaction(function () use ($type, $summary, $nextFollowUp, $clientNotes, $nextAction, $stage, $lostReason, $at, $details, $contactIds, $files, $meeting, $staffIds) {
            $this->recordInteraction([
                ...$details,
                'type' => $type,
                'description' => $summary,
                'client_notes' => $clientNotes,
                'next_action' => $nextAction,
                'follow_up_date' => $stage->isOpen() ? $nextFollowUp : null,
                'happened_at' => $at ?? now(),
            ], $contactIds, $files, $meeting, $staffIds);

            $this->update(['stage' => $stage, 'lost_reason' => $lostReason]);
        });
    }

    /**
     * Plan a meeting, with a task that reminds of it.
     *
     * @param  array<int, int|string>  $contactIds
     * @param  array<int, int|string>  $staffIds
     */
    public function planMeeting(
        ActivityType $type,
        string $subject,
        CarbonInterface $at,
        ?string $agenda = null,
        array $contactIds = [],
        array $staffIds = [],
        ?User $remind = null,
        bool $changeStatus = false,
    ): Activity {
        return DB::transaction(function () use ($type, $subject, $at, $agenda, $contactIds, $staffIds, $remind, $changeStatus) {
            $meeting = $this->activities()->create([
                'type' => $type,
                'is_planned' => true,
                'subject' => $subject,
                'agenda' => $agenda,
                'description' => '',
                'happened_at' => $at,
            ]);
            $meeting->contacts()->sync($this->contacts()->whereKey($contactIds)->pluck('id'));
            $meeting->staff()->sync($staffIds);

            $this->tasks()->create([
                'title' => mb_substr("Meeting: {$subject}", 0, 255),
                'due_at' => $at,
                'assigned_to' => $remind?->id,
                'activity_id' => $meeting->id,
            ]);
            $this->unsetRelation('nextTask');

            if ($changeStatus) {
                $this->update(['stage' => LeadStage::MeetingScheduled]);
            }

            return $meeting;
        });
    }

    /** What we still have to ask, one line per question with its open follow-ups. @return array<int, string> */
    public function openQuestionLines(?QuestionStatus $status = null): array
    {
        return $this->questions()->open()->with('followUps')
            ->when($status, fn (Builder $query) => $query->where('status', $status))->get()
            ->map(function (LeadQuestion $question) {
                $followUps = $question->openFollowUps()->implode('clarification', '; ');

                return $question->text.($followUps ? " ({$followUps})" : '');
            })
            ->all();
    }

    /**
     * Copy questions from the question bank, leaving out those the lead already has.
     *
     * @param  array<int, int|string>  $questionIds
     */
    public function addQuestions(array $questionIds): int
    {
        $questions = Question::active()->whereKey($questionIds)
            ->whereNotIn('id', $this->questions()->whereNotNull('question_id')->pluck('question_id'))
            ->orderBy('id')->get();

        DB::transaction(fn () => $questions->each(fn (Question $question) => $this->questions()->create([
            'question_id' => $question->id,
            ...$question->only(['text', 'category', 'purpose']),
        ])));

        return $questions->count();
    }

    /** @param  array<int, string>  $names */
    public function requestDocuments(array $names): void
    {
        foreach ($names as $name) {
            $this->documentRequests()->firstOrCreate(['name' => trim($name)]);
        }
    }

    /**
     * Attach already stored files, with a single timeline entry for the whole batch.
     *
     * @param  array<string, string>  $files  Path on the private disk => original file name
     * @param  string|null  $title  Name for the files; numbered when there are several
     */
    public function attachFiles(
        array $files,
        ?DocumentRequest $request = null,
        DocumentCategory $category = DocumentCategory::ClientFile,
        ?string $title = null,
        ?string $description = null,
    ): void {
        $title = $title ?: $request?->name;

        DB::transaction(function () use ($files, $request, $category, $title, $description) {
            $number = 0;

            foreach ($files as $path => $name) {
                $number++;

                $this->documents()->create([
                    'category' => $category,
                    'title' => $title
                        ? mb_substr($title, 0, 245).(count($files) > 1 ? " ({$number})" : '')
                        : mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 255),
                    'description' => $description,
                    'file_path' => $path,
                    'file_name' => $name,
                ]);
            }

            Activity::log(
                count($files).' file(s) uploaded: '.($title ?: $category->getLabel()),
                ActivityType::Document,
                lead: $this,
            );

            $request?->markReceived();
        });
    }

    /** Keep a converted lead in step with its project: proposal sent, won or lost. */
    public function followProjectStatus(ProjectStatus $status): void
    {
        $stage = LeadStage::fromProjectStatus($status);

        if ($stage && $stage !== $this->stage) {
            $this->update(['stage' => $stage]);
        }
    }

    /** The requirements as "Label: value" lines, skipping empty ones. */
    public function requirementsSummary(bool $withInternal = true, bool $withItems = true): string
    {
        return collect(self::REQUIREMENTS)
            ->when(! $withInternal, fn ($labels) => $labels->except(self::INTERNAL))
            ->filter(fn (string $label, string $field) => filled($this->{$field}))
            ->map(fn (string $label, string $field) => "{$label}: {$this->{$field}}")
            ->when($withItems ? $this->requirementTitles() : '', fn ($lines, string $titles) => $lines->push("Requirements:\n{$titles}"))
            ->implode("\n");
    }

    /** The features they asked for, as a starting point for a proposal. */
    public function proposalScope(): ?string
    {
        return implode("\n", array_filter([$this->required_features, $this->requirementTitles()])) ?: null;
    }

    private function requirementTitles(): string
    {
        return $this->requirements()->where('status', '!=', RequirementStatus::Rejected)->oldest('id')->pluck('title')
            ->map(fn (string $title) => "• {$title}")
            ->implode("\n");
    }

    /** Null when we only know them on Messenger or by email. */
    public function whatsappUrl(?string $message = null): ?string
    {
        $number = $this->whatsapp ?: $this->phone;

        return $number ? PhoneNumber::whatsappUrl($number, $message) : null;
    }

    /** Message asking the lead to confirm what we understood and send the missing papers. */
    public function whatsappSummary(): string
    {
        $summary = $this->requirementsSummary(withInternal: false);
        $pending = $this->documentRequests()->pending()->pluck('name');

        return implode("\n\n", array_filter([
            "Hello {$this->name}, thank you for talking with ".setting('company_name').'.',
            $summary ? "This is what we understood:\n{$summary}" : null,
            $pending->isNotEmpty() ? "Please send us photos of:\n".$pending->map(fn (string $name) => "- {$name}")->implode("\n") : null,
            'Please tell us if anything is wrong or missing.',
        ]));
    }

    protected static function booted(): void
    {
        static::saving(function (Lead $lead) {
            // The column cannot be null; a lead may have only a Messenger link.
            $lead->phone ??= '';

            if ($lead->stage !== LeadStage::Lost) {
                $lead->lost_reason = null;
            }
        });

        // A lead added by an employee is theirs, otherwise they could not see it.
        static::creating(function (Lead $lead) {
            if (auth()->user()?->isAdmin() === false) {
                $lead->assigned_to ??= auth()->id();
            }
        });

        static::created(fn (Lead $lead) => Activity::log(
            "Lead added from {$lead->source->getLabel()}",
            lead: $lead,
        ));

        static::updated(function (Lead $lead) {
            // The lead is theirs now; otherwise they would keep access after handing it over again.
            if ($lead->wasChanged('assigned_to') && $lead->assigned_to) {
                $lead->participants()->detach($lead->assigned_to);
                $lead->unsetRelation('participants');
            }

            if ($lead->wasChanged('stage')) {
                Activity::log(
                    "Lead status changed to {$lead->stage->getLabel()}".($lead->lost_reason ? ": {$lead->lost_reason}" : ''),
                    ActivityType::Status,
                    lead: $lead,
                );
            }
        });

        // Files and history already handed over to a client stay with that client.
        static::deleting(function (Lead $lead) {
            $lead->documents()->whereNull('client_id')->get()->each->delete();
            $lead->activities()->whereNull('client_id')->delete();
            $lead->tasks()->whereNull('client_id')->delete();
            $lead->requirements()->whereNull('client_id')->delete();

            // Conversations handed over to the client still name these people.
            $contacts = $lead->contacts()->whereNull('client_id');
            $lead->client_id ? $contacts->update(['client_id' => $lead->client_id]) : $contacts->delete();
        });
    }
}
