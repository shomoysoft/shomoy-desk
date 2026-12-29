<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One item on a lead's document checklist: a paper we asked for, and when it arrived. */
#[Fillable(['lead_id', 'name', 'received_at'])]
class DocumentRequest extends Model
{
    /** Suggestions for the checklist; any free text is allowed. */
    public const COMMON = [
        'Cash memo', 'Invoice / bill', 'Daily sales report', 'Monthly report', 'Stock register',
        'Due / baki list', 'Customer list', 'Product / price list', 'Salary sheet', 'Existing Excel file',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @param  Builder<DocumentRequest>  $query */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('received_at');
    }

    public function markReceived(): void
    {
        if (! $this->received_at) {
            $this->update(['received_at' => now()]);
        }
    }

    protected static function booted(): void
    {
        static::saved(function (DocumentRequest $request) {
            if ($request->received_at) {
                $request->lead->advanceByProgress();
            }
        });
    }
}
