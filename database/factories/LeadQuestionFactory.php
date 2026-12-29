<?php

namespace Database\Factories;

use App\Enums\QuestionCategory;
use App\Models\Lead;
use App\Models\LeadQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LeadQuestion> */
class LeadQuestionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'lead_id' => Lead::factory(),
            'text' => fake()->unique()->sentence().'?',
            'category' => QuestionCategory::Inventory,
        ];
    }
}
