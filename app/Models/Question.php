<?php

namespace App\Models;

use App\Enums\QuestionCategory;
use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A reusable question in the question bank. Leads get their own copy of it. */
#[Fillable(['text', 'category', 'purpose', 'is_active'])]
class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    protected $attributes = [
        'category' => 'general',
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'category' => QuestionCategory::class,
            'is_active' => 'boolean',
        ];
    }

    public function leadQuestions(): HasMany
    {
        return $this->hasMany(LeadQuestion::class);
    }

    /** @param  Builder<Question>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
