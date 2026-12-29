<?php

namespace Database\Factories;

use App\Models\Client;
use App\Models\Requirement;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Requirement> */
class RequirementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'title' => 'Inventory in KG and square feet',
            'category' => 'Inventory',
        ];
    }
}
