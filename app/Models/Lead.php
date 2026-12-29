<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Enums\ProjectStatus;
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
    'name', 'phone', 'email', 'address', 'source', 'interest', 'stage', 'assigned_to', 'next_follow_up_date',
    'business_name', 'business_type', 'branches', 'staff_count', 'software_users', 'current_process', 'current_software',
    'problems', 'required_features', 'reports_used', 'budget', 'deadline', 'decision_maker', 'notes', 'lost_reason',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory;

    /** Answers collected on the call, with the label used in summaries. */
    public const REQUIREMENTS = [
        'business_name' => 'Business',
        'business_type' => 'Business type',
        'interest' => 'Interested in',
        'branches' => 'Branches',
        'staff_count' => 'Staff',
        'software_users' => 'Software users',
        'current_process' => 'Current process',
        'current_software' => 'Current software',
        'problems' => 'Main problems',
        'required_features' => 'Required features',
        'reports_used' => 'Reports needed',
        'budget' => 'Budget',
        'deadline' => 'Deadline',
        'decision_maker' => 'Decision maker',
    ];

    /** Answers that are for us only and never go into a message to the lead. */
    private const INTERNAL = ['budget', 'decision_maker'];

    public const PROCESSES = [
        'paper' => 'Paper / khata',
        'excel' => 'Excel',
        'software' => 'Existing software',
        'mixed' => 'Mixed',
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

    public function documentRequests(): HasMany
    {
        return $this->hasMany(DocumentRequest::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** @param  Builder<Lead>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('stage', LeadStage::open());
    }

    /**
     * Open leads to call today, including the ones missed on earlier days.
     *
     * @param  Builder<Lead>  $query
     */
    public function scopeDueForFollowUp(Builder $query): void
    {
        $query->open()->whereDate('next_follow_up_date', '<=', today());
    }

    public function label(): string
    {
        return $this->business_name ? "{$this->name} ({$this->business_name})" : $this->name;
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
        return filled($this->problems) || filled($this->required_features);
    }

    /**
     * Save a contact with the lead: the answers, papers asked for, a timeline entry and the next step.
     *
     * @param  array<string, mixed>  $answers  Lead attributes collected during the contact
     * @param  array<int, string>  $requestedDocuments  Names to add to the document checklist
     */
    public function logContact(
        ActivityType $type,
        ?string $summary = null,
        ?CarbonInterface $nextFollowUp = null,
        array $answers = [],
        array $requestedDocuments = [],
        bool $isLost = false,
        ?string $lostReason = null,
    ): void {
        DB::transaction(function () use ($type, $summary, $nextFollowUp, $answers, $requestedDocuments, $isLost, $lostReason) {
            $next = match (true) {
                $isLost => 'Not interested'.($lostReason ? ": {$lostReason}" : ''),
                $nextFollowUp !== null => 'Next follow-up: '.$nextFollowUp->format('d M Y'),
                default => null,
            };

            Activity::log(
                implode(' · ', array_filter([$summary ?: 'Contacted '.$this->label(), $next])),
                $type,
                lead: $this,
            );

            $this->fill($answers);
            $this->next_follow_up_date = $nextFollowUp;

            if ($isLost) {
                $this->fill(['stage' => LeadStage::Lost, 'lost_reason' => $lostReason])->save();

                return;
            }

            // Talking to a lost lead again reopens it.
            if (in_array($this->stage, [LeadStage::New, LeadStage::Lost], true)) {
                $this->stage = LeadStage::Contacted;
            }

            $this->save();
            $this->requestDocuments($requestedDocuments);
            $this->advanceByProgress();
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
     */
    public function attachFiles(array $files, ?DocumentRequest $request = null): void
    {
        DB::transaction(function () use ($files, $request) {
            foreach ($files as $path => $name) {
                $this->documents()->create([
                    'category' => DocumentCategory::ClientFile,
                    'title' => mb_substr($request->name ?? pathinfo($name, PATHINFO_FILENAME), 0, 255),
                    'file_path' => $path,
                    'file_name' => $name,
                ]);
            }

            Activity::log(
                count($files).' file(s) uploaded'.($request ? ": {$request->name}" : ''),
                ActivityType::Document,
                lead: $this,
            );

            $request?->markReceived();
        });
    }

    /** Move forward to the stage the collected information proves. Never moves backwards. */
    public function advanceByProgress(): void
    {
        if (! $this->hasRequirements()) {
            return;
        }

        $allReceived = $this->documentRequests()->exists() && ! $this->documentRequests()->pending()->exists();
        $stage = $allReceived ? LeadStage::DocumentsReceived : LeadStage::RequirementsCollected;

        if ($this->stage->isOpen() && $this->stage->isBefore($stage)) {
            $this->update(['stage' => $stage]);
        }
    }

    /** Keep a converted lead in step with its project: proposal sent, won or lost. */
    public function followProjectStatus(ProjectStatus $status): void
    {
        $stage = LeadStage::fromProjectStatus($status);

        if ($stage && $stage !== $this->stage) {
            $this->update(['stage' => $stage]);
        }
    }

    /** The answers as "Label: value" lines, skipping empty ones. */
    public function requirementsSummary(bool $withInternal = true): string
    {
        return collect(self::REQUIREMENTS)
            ->when(! $withInternal, fn ($labels) => $labels->except(self::INTERNAL))
            ->filter(fn (string $label, string $field) => filled($this->{$field}))
            ->map(fn (string $label, string $field) => "{$label}: ".($field === 'current_process'
                ? (self::PROCESSES[$this->current_process] ?? $this->current_process)
                : $this->{$field}))
            ->implode("\n");
    }

    /** WhatsApp chat link; local numbers (01…) get the Bangladesh country code. */
    public function whatsappUrl(?string $message = null): string
    {
        $number = preg_replace('/\D+/', '', $this->phone);
        $number = preg_replace('/^00/', '', $number);
        $number = preg_replace('/^0(?=1\d{9}$)/', '880', $number);

        return "https://wa.me/{$number}".($message ? '?text='.rawurlencode($message) : '');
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
            if (! $lead->stage->isOpen()) {
                $lead->next_follow_up_date = null;
            }

            if ($lead->stage !== LeadStage::Lost) {
                $lead->lost_reason = null;
            }
        });

        static::created(fn (Lead $lead) => Activity::log(
            "Lead added from {$lead->source->getLabel()}",
            lead: $lead,
        ));

        static::updated(function (Lead $lead) {
            if ($lead->wasChanged('stage')) {
                Activity::log("Lead stage changed to {$lead->stage->getLabel()}", ActivityType::Status, lead: $lead);
            }
        });

        // Files and history already handed over to a client stay with that client.
        static::deleting(function (Lead $lead) {
            $lead->documents()->whereNull('client_id')->get()->each->delete();
            $lead->activities()->whereNull('client_id')->delete();
        });
    }
}
