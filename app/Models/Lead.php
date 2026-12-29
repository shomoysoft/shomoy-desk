<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Enums\ProjectStatus;
use App\Enums\RequirementStatus;
use App\Models\Concerns\IsBusiness;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** Someone who may become a client: contact details, requirements and the next follow-up. */
#[Fillable([
    'name', 'phone', 'whatsapp', 'email', 'address', 'source', 'interest', 'stage', 'assigned_to', 'next_follow_up_date',
    'business_name', 'business_type', 'website', 'business_overview', 'current_process', 'problems', 'solution_needed',
    'required_features', 'budget', 'deadline', 'observations', 'notes', 'lost_reason',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory;

    use IsBusiness {
        nextFollowUpAt as private nextTaskDueAt;
    }

    /** What we learn about the business, with the label used on the profile and in summaries. */
    public const REQUIREMENTS = [
        'business_overview' => 'What the business does',
        'current_process' => 'How they manage it now',
        'problems' => 'Problems they are facing',
        'solution_needed' => 'Solution they need',
        'required_features' => 'Features they asked for',
        'budget' => 'Budget',
        'deadline' => 'Expected timeline',
        'observations' => 'Our observations and recommendations',
    ];

    /** Answers that are for us only and never go into a message to the lead. */
    private const INTERNAL = ['budget', 'observations'];

    /** Any of these means the requirements have been collected. */
    private const NEEDS = ['problems', 'solution_needed', 'required_features'];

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
            'next_follow_up_date' => 'date',
            'converted_at' => 'datetime',
        ];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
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

    public function documentRequests(): HasMany
    {
        return $this->hasMany(DocumentRequest::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Employees see only the leads assigned to them; admins see all.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->where($this->qualifyColumn('assigned_to'), $user->id);
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->assigned_to === $user->id;
    }

    /** @param  Builder<Lead>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('stage', LeadStage::open());
    }

    /**
     * Open leads to contact today, including the ones missed on earlier days.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeDueForFollowUp(Builder $query): void
    {
        $query->open()->whereDate('next_follow_up_date', '<=', today());
    }

    /**
     * Open leads with a follow-up planned after today.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeUpcomingFollowUp(Builder $query): void
    {
        $query->open()->whereDate('next_follow_up_date', '>', today());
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

    /** The follow-up date of the lead or its first open activity, whichever is earlier. */
    public function nextFollowUpAt(): ?CarbonInterface
    {
        return collect([$this->next_follow_up_date, $this->nextTaskDueAt()])->filter()->sort()->first();
    }

    public function isConverted(): bool
    {
        return $this->project_id !== null;
    }

    public function isFollowUpOverdue(): bool
    {
        return $this->stage->isOpen() && (bool) $this->next_follow_up_date?->isBefore(today());
    }

    public function hasRequirements(): bool
    {
        return collect(self::NEEDS)->contains(fn (string $field) => filled($this->{$field}));
    }

    /**
     * Record a conversation and move the lead to its next follow-up and status.
     *
     * @param  array<string, mixed>  $details  More about the interaction: subject, direction, our_questions, decisions
     * @param  array<int, int|string>  $contactIds  Who took part
     * @param  array<string, string>  $files  Path on the private disk => original file name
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
    ): void {
        // Talking to a new or lost lead makes it "Contacted" unless another status was chosen.
        $stage ??= in_array($this->stage, [LeadStage::New, LeadStage::Lost], true) ? LeadStage::Contacted : $this->stage;

        DB::transaction(function () use ($type, $summary, $nextFollowUp, $clientNotes, $nextAction, $stage, $lostReason, $at, $details, $contactIds, $files) {
            $this->recordInteraction([
                ...$details,
                'type' => $type,
                'description' => $summary,
                'client_notes' => $clientNotes,
                'next_action' => $nextAction,
                'follow_up_date' => $stage->isOpen() ? $nextFollowUp : null,
                'happened_at' => $at ?? now(),
            ], $contactIds, $files);

            $this->update(['stage' => $stage, 'lost_reason' => $lostReason, 'next_follow_up_date' => $nextFollowUp]);
        });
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

    public function whatsappUrl(?string $message = null): string
    {
        return PhoneNumber::whatsappUrl($this->whatsapp ?: $this->phone, $message);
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
            // Writing down the first need moves an early lead forward, unless a status was chosen by hand.
            $hadRequirements = collect(self::NEEDS)->contains(fn (string $field) => filled($lead->getOriginal($field)));

            if ($lead->exists && ! $lead->isDirty('stage') && ! $hadRequirements && $lead->hasRequirements()
                && $lead->stage->isBefore(LeadStage::RequirementsCollected)) {
                $lead->stage = LeadStage::RequirementsCollected;
            }

            if (! $lead->stage->isOpen()) {
                $lead->next_follow_up_date = null;
            }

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
