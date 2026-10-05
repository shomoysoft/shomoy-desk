<?php

namespace Database\Factories;

use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Project> */
class ProjectFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'name' => fake()->randomElement(['Company Website', 'E-commerce Store', 'Inventory Management System', 'School Management Software']),
            'type' => fake()->randomElement(Project::TYPES),
            'status' => ProjectStatus::InProgress,
            'start_date' => now()->subWeeks(2),
            'expected_delivery_date' => now()->addWeeks(3),
            'total_value' => 35000,
        ];
    }
}
