<?php

namespace Database\Factories;

use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Client> */
class ClientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_name' => fake()->company(),
            'contact_person' => fake()->name(),
            'designation' => 'Managing Director',
            'phone' => '017'.fake()->numerify('########'),
            'email' => fake()->companyEmail(),
            'address' => fake()->address(),
        ];
    }
}
