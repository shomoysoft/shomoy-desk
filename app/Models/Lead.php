<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Enums\ProjectStatus;
use App\Enums\RequirementStatus;
use App\Models\Concerns\CleansPhoneNumbers;
use App\Models\Concerns\IsBusiness;
use App\Support\PhoneNumber;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Someone who may become a client: contact details, the service they want, and what was said and planned. */
#[Fillable([
    'name', 'phone', 'whatsapp', 'messenger_url', 'email', 'country', 'address', 'source', 'interest', 'stage', 'assigned_to',
    'business_name', 'business_type', 'website', 'business_overview', 'current_process', 'problems', 'solution_needed',
    'required_features', 'budget', 'deadline', 'observations', 'notes', 'lost_reason',
    'products_services', 'current_tools', 'business_rules', 'technical_notes',
])]
class Lead extends Model
{
    use CleansPhoneNumbers;

    /** @use HasFactory<LeadFactory> */
    use HasFactory;

    use IsBusiness;

    /** What we learn about the business, with the label used on the profile and in summaries. */
    public const REQUIREMENTS = [
        'business_overview' => 'Business overview',
        'products_services' => 'Products and services',
        'current_process' => 'How they manage it now',
        'current_tools' => 'Software and tools they use',
        'problems' => 'Problems they are facing',
        'solution_needed' => 'Solution they need',
        'required_features' => 'Features they asked for',
        'business_rules' => 'Business rules and calculations',
        'budget' => 'Budget',
        'deadline' => 'Timeline',
        'technical_notes' => 'Technical notes',
        'observations' => 'Our observations and recommendations',
    ];

    /** The part of REQUIREMENTS with its own tab. The rest is part of the business information. */
    public const REQUIREMENT_DETAILS = [
        'products_services', 'current_process', 'current_tools', 'problems', 'required_features', 'business_rules',
        'technical_notes', 'observations',
    ];

    /** Suggestions for the interested services; any free text is allowed. */
    public const SERVICES = [
        'Software Development', 'Web Application', 'Website', 'Mobile App', 'AI Solution', 'AI Automation', 'E-commerce',
    ];

    /** Between the services in the "interest" column. */
    public const SERVICE_SEPARATOR = ', ';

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

    /** The next scheduled meeting. It stays the next one after its time has passed, until it is completed, cancelled or moved. */
    public function nextSchedule(): HasOne
    {
        return $this->hasOne(Activity::class)->ofMany(['happened_at' => 'min', 'id' => 'min'], fn (Builder $query) => $query->planned());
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

    /** Questions of the question bank that were answered or prepared for this lead. */
    public function questions(): HasMany
    {
        return $this->hasMany(LeadQuestion::class)->orderBy('position')->orderBy('id');
    }

    /** Papers asked for before the lead page was simplified. */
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

    /** Leads with a scheduled meeting, whatever their status is. @param  Builder<Lead>  $query */
    public function scopeUpcoming(Builder $query): void
    {
        $query->whereHas('activities', fn (Builder $activity) => $activity->planned());
    }

    /**
     * The dates a list needs: next_schedule_at and last_contact_at.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeWithSchedule(Builder $query): void
    {
        $query->with('nextSchedule')
            ->withMin(['activities as next_schedule_at' => fn (Builder $activity) => $activity->planned()], 'happened_at')
            ->withMax(['activities as last_contact_at' => fn (Builder $activity) => $activity->contact()], 'happened_at')
            ->withCasts(['next_schedule_at' => 'datetime', 'last_contact_at' => 'datetime']);
    }

    /** The services they are interested in. @return array<int, string> */
    public function services(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(trim(self::SERVICE_SEPARATOR), $this->interest ?? ''))));
    }

    public function label(): string
    {
        return $this->business_name && $this->name ? "{$this->name} ({$this->business_name})" : $this->businessName();
    }

    public static function contactColumns(): array
    {
        return ['name' => 'name', 'phone' => 'phone', 'whatsapp' => 'whatsapp', 'email' => 'email'];
    }

    public function businessName(): string
    {
        return $this->business_name ?: $this->name;
    }

    protected function numberCountry(): ?string
    {
        return $this->country;
    }

    public function storageFolder(): string
    {
        return 'leads/'.$this->getKey();
    }

    public function isConverted(): bool
    {
        return $this->project_id !== null;
    }

    /**
     * Give the lead to someone else, with a note in the history for the new person.
     *
     * @param  bool  $keepAccess  The previous person can still open the lead
     */
    public function handOver(User $to, string $note, bool $keepAccess = false): void
    {
        $from = $this->assignee;

        DB::transaction(function () use ($from, $to, $note, $keepAccess) {
            $this->update(['assigned_to' => $to->id]);

            if ($from && $keepAccess) {
                $this->participants()->syncWithoutDetaching([$from->id]);
            }

            $this->recordInteraction([
                'type' => ActivityType::Note,
                'subject' => 'Handed over '.($from ? "from {$from->name} " : '')."to {$to->name}",
                'description' => $note,
            ]);
        });

        $this->unsetRelation('assignee')->unsetRelation('participants');
    }

    /** Closed tasks that say something. The open ones became scheduled meetings. */
    public function earlierTasks(): HasMany
    {
        return $this->tasks()->whereIn('status', ['completed', 'cancelled'])->where(fn (Builder $task) => $task
            ->where('title', '!=', Task::FOLLOW_UP)
            ->orWhereNotNull('description')
            ->orWhereNotNull('completion_notes'));
    }

    /** A plain follow-up that nobody has worked on does not stop a wrong lead from being deleted. */
    protected function tasksToKeep(): HasMany
    {
        return $this->tasks()->whereNot(fn (Builder $task) => $task
            ->where('title', Task::FOLLOW_UP)
            ->where('status', 'pending')
            ->whereNull('activity_id'));
    }

    /**
     * Attach already stored files, with a single timeline entry for the whole batch.
     *
     * @param  array<string, string>  $files  Path on the private disk => original file name
     * @param  string|null  $title  Name for the files; numbered when there are several
     */
    public function attachFiles(
        array $files,
        ?string $title = null,
        ?string $note = null,
        DocumentCategory $category = DocumentCategory::ClientFile,
    ): void {
        DB::transaction(function () use ($files, $title, $note, $category) {
            $number = 0;

            foreach ($files as $path => $name) {
                $number++;

                $this->documents()->create([
                    'category' => $category,
                    'title' => $title
                        ? mb_substr($title, 0, 245).(count($files) > 1 ? " ({$number})" : '')
                        : mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 255),
                    'description' => $note,
                    'file_path' => $path,
                    'file_name' => $name,
                ]);
            }

            Activity::log(
                count($files).' file(s) uploaded: '.($title ?: $category->getLabel()),
                ActivityType::Document,
                lead: $this,
            );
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

    /** What we know about their needs as "Label: value" lines, skipping empty ones. */
    public function requirementsSummary(bool $withItems = true): string
    {
        return collect(self::REQUIREMENTS)
            ->filter(fn (string $label, string $field) => filled($this->{$field}))
            ->map(fn (string $label, string $field) => "{$label}: {$this->{$field}}")
            ->when($withItems ? $this->requirementTitles() : '', fn ($lines, string $titles) => $lines->push("Requirements:\n{$titles}"))
            ->implode("\n");
    }

    /**
     * Everything we learned about them, complete and without markup, to use outside this application.
     * Phone numbers, email and address are left out: they say nothing about what they need.
     */
    public function plainText(): string
    {
        $details = collect([
            'Business type' => $this->business_type,
            'Service they need' => $this->interest,
            ...collect(self::REQUIREMENTS)->mapWithKeys(fn (string $label, string $field) => [$label => $this->{$field}]),
            'Website' => $this->website,
            'General notes' => $this->notes,
        ])->filter(filled(...))->map(fn (string $text, string $label) => "{$label}:\n{$text}");

        return collect([
            'BUSINESS AND REQUIREMENTS' => $details,
            'QUESTIONS AND ANSWERS' => $this->questionTexts(),
            'EARLIER REQUIREMENTS' => $this->requirements()->oldest('id')->get()->map(fn (Requirement $requirement) => implode("\n", array_filter([
                "{$requirement->title} ({$requirement->status->getLabel()})",
                $requirement->description,
                $requirement->notes ? "Internal notes: {$requirement->notes}" : null,
            ]))),
            'EARLIER TASKS' => $this->earlierTasks()->oldest('id')->get()->map(fn (Task $task) => implode("\n", array_filter([
                "{$task->title} ({$task->status->getLabel()})",
                $task->description,
                $task->completion_notes ? "Result: {$task->completion_notes}" : null,
            ]))),
            'MEETINGS AND NOTES, THE OLDEST FIRST' => $this->communications()->oldest('happened_at')->oldest('id')->get()
                ->filter(fn (Activity $activity) => ! $activity->is_planned || filled($activity->agenda))
                ->map(fn (Activity $activity) => $activity->plainText()),
        ])
            ->filter(fn (Collection $texts) => $texts->isNotEmpty())
            ->map(fn (Collection $texts, string $heading) => "=== {$heading} ===\n\n".$texts->implode("\n\n"))
            ->prepend($this->businessName())
            ->implode("\n\n\n");
    }

    /** @return Collection<int, string> */
    private function questionTexts(): Collection
    {
        $answer = fn (LeadQuestionAnswer $answer) => ($answer->answer ?? 'Not answered').($answer->notes ? " ({$answer->notes})" : '');

        return $this->questions()->with(['answers', 'followUps'])->get()->toBase()
            ->map(fn (LeadQuestion $question) => collect([$question->text])
                ->push($question->answers->isEmpty() ? 'Not answered' : $answer($question->answers->first()))
                ->concat($question->answers->skip(1)->map(fn (LeadQuestionAnswer $earlier) => 'Earlier answer: '.$answer($earlier)))
                ->concat($question->followUps->map(fn (LeadQuestionAnswer $followUp) => "{$followUp->clarification} {$answer($followUp)}"))
                ->implode("\n"));
    }

    /** What they asked for, as a starting point for a proposal. */
    public function proposalScope(): ?string
    {
        return implode("\n", array_filter([$this->required_features, $this->requirementTitles()])) ?: $this->solution_needed;
    }

    private function requirementTitles(): string
    {
        return $this->requirements()->where('status', '!=', RequirementStatus::Rejected)->oldest('id')->pluck('title')
            ->map(fn (string $title) => "• {$title}")
            ->implode("\n");
    }

    /** Null when we only know them on Messenger or by email. */
    public function whatsappUrl(): ?string
    {
        $number = $this->whatsapp ?: $this->phone;

        return $number ? PhoneNumber::whatsappUrl($number) : null;
    }

    protected static function booted(): void
    {
        static::saving(function (Lead $lead) {
            // These columns cannot be null. A lead may have only a business name, or only a Messenger link.
            $lead->name ??= '';
            $lead->phone ??= '';
            $lead->country ??= PhoneNumber::country($lead->phone) ?? PhoneNumber::country($lead->whatsapp);

            if ($lead->stage !== LeadStage::Lost) {
                $lead->lost_reason = null;
            }
        });

        // A lead without a contact person uses its business name for the contact, which has to follow a change of that name.
        static::updating(function (Lead $lead) {
            if ($lead->name === '' && $lead->business_name && $lead->isDirty('business_name')) {
                $lead->contacts()->whereKey($lead->primary_contact_id)->where('name', $lead->getOriginal('business_name'))
                    ->update(['name' => $lead->business_name]);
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
