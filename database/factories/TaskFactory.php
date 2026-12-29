<?php

namespace Database\Factories;

use App\Models\Client;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Task> */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'title' => 'Collect the inventory records',
            'due_at' => now()->addDay(),
        ];
    }
}
