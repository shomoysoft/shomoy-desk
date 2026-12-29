<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\PaymentMethod;
use App\Models\Concerns\FollowsProject;
use App\Support\DocumentNumber;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/** Money actually received from a client. Each payment gets its own receipt number. */
#[Fillable(['project_id', 'payment_request_id', 'amount', 'method', 'reference', 'paid_at', 'received_by', 'notes'])]
class Payment extends Model
{
    use FollowsProject, HasFactory;

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'amount' => 'decimal:2',
            'paid_at' => 'date',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function document(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable');
    }

    /** Recalculate the cached project total and the linked payment request(s) status. */
    public function syncTotals(): void
    {
        $this->project?->recalculateReceived();
        $this->paymentRequest?->refreshStatus();

        $previousRequestId = $this->getOriginal('payment_request_id');
        if ($previousRequestId && $previousRequestId !== $this->payment_request_id) {
            PaymentRequest::find($previousRequestId)?->refreshStatus();
        }

        $previousProjectId = $this->getOriginal('project_id');
        if ($previousProjectId && $previousProjectId !== $this->project_id) {
            Project::find($previousProjectId)?->recalculateReceived();
        }
    }

    protected static function booted(): void
    {
        static::creating(function (Payment $payment) {
            $payment->receipt_number ??= DocumentNumber::next(DocumentNumber::RECEIPT);
            $payment->received_by ??= auth()->id();
        });

        static::saved(fn (Payment $payment) => $payment->syncTotals());

        static::deleted(function (Payment $payment) {
            $payment->project?->recalculateReceived();
            $payment->paymentRequest?->refreshStatus();
            $payment->document?->delete();

            Activity::log(
                "Payment {$payment->receipt_number} of ".taka($payment->amount).' deleted',
                ActivityType::Payment,
                project: $payment->project,
            );
        });

        static::created(fn (Payment $payment) => Activity::log(
            taka($payment->amount).' payment received via '.$payment->method->getLabel()
                .($payment->reference ? " (Ref: {$payment->reference})" : '')
                ." — receipt {$payment->receipt_number}",
            ActivityType::Payment,
            project: $payment->project,
            at: $payment->paid_at->copy()->setTimeFrom(now()),
        ));
    }
}
