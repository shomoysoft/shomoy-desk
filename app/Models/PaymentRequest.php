<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\PaymentRequestStatus;
use App\Models\Concerns\FollowsProject;
use App\Support\DocumentNumber;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/** A proforma invoice asking the client for one stage of the project payment. */
#[Fillable(['project_id', 'stage', 'percentage', 'amount', 'issue_date', 'due_date', 'status', 'notes'])]
class PaymentRequest extends Model
{
    use FollowsProject, HasFactory;

    public const STAGES = [
        'Project Commencement', 'Advance Payment', 'Milestone Payment', 'Design Approval',
        'Development Completion', 'Final Delivery', 'Maintenance / Renewal',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentRequestStatus::class,
            'percentage' => 'decimal:2',
            'amount' => 'decimal:2',
            'issue_date' => 'date',
            'due_date' => 'date',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function document(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable');
    }

    /** @param  Builder<PaymentRequest>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', PaymentRequestStatus::open());
    }

    /** @param  Builder<PaymentRequest>  $query */
    public function scopeOverdue(Builder $query): void
    {
        $query->open()->whereNotNull('due_date')->whereDate('due_date', '<', today());
    }

    public function paidAmount(): float
    {
        return (float) ($this->relationLoaded('payments')
            ? $this->payments->sum('amount')
            : $this->payments()->sum('amount'));
    }

    public function balance(): float
    {
        return max(0, (float) $this->amount - $this->paidAmount());
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, PaymentRequestStatus::open(), true)
            && $this->due_date?->isBefore(today());
    }

    public function refreshStatus(): void
    {
        if ($this->status === PaymentRequestStatus::Cancelled) {
            return;
        }

        // Always query (a loaded relation may predate the payment) and write straight to the
        // database, since this instance's in-memory status may already be stale.
        $paid = (float) $this->payments()->sum('amount');
        $this->unsetRelation('payments');

        $status = match (true) {
            $paid >= (float) $this->amount => PaymentRequestStatus::Paid,
            $paid > 0 => PaymentRequestStatus::PartiallyPaid,
            default => PaymentRequestStatus::Pending,
        };

        static::whereKey($this->getKey())->update(['status' => $status]);
        $this->forceFill(['status' => $status])->syncOriginalAttribute('status');
    }

    public function label(): string
    {
        return "{$this->number} — {$this->stage} (".taka($this->amount).')';
    }

    protected static function booted(): void
    {
        static::creating(function (PaymentRequest $request) {
            $request->number ??= DocumentNumber::next(DocumentNumber::PAYMENT_REQUEST);
            $request->status ??= PaymentRequestStatus::Pending;
        });

        static::created(fn (PaymentRequest $request) => Activity::log(
            "Payment request {$request->number} created — {$request->stage}, ".taka($request->amount),
            ActivityType::Invoice,
            project: $request->project,
        ));

        static::updated(function (PaymentRequest $request) {
            if ($request->wasChanged('status') && $request->status === PaymentRequestStatus::Cancelled) {
                Activity::log("Payment request {$request->number} cancelled", ActivityType::Invoice, project: $request->project);
            }
        });
    }
}
