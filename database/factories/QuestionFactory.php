<?php

namespace Database\Factories;

use App\Enums\QuestionCategory;
use App\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Question> */
class QuestionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'text' => fake()->unique()->sentence().'?',
            'category' => QuestionCategory::Inventory,
        ];
    }
}
