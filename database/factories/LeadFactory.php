<?php

namespace Database\Factories;

use App\Enums\LeadSource;
use App\Enums\LeadStage;
use App\Models\Lead;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Lead> */
class LeadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => '01'.fake()->numerify('#########'),
            'source' => LeadSource::Facebook,
            'interest' => 'Management System',
            'stage' => LeadStage::New,
        ];
    }

    public function withFollowUp(CarbonInterface $date): static
    {
        return $this->afterCreating(fn (Lead $lead) => $lead->planFollowUp($date, assignee: $lead->assignee));
    }

    public function withRequirements(): static
    {
        return $this->state(fn () => [
            'stage' => LeadStage::RequirementsCollected,
            'business_name' => fake()->company(),
            'business_type' => 'Wholesale shop',
            'current_process' => 'Writes everything in a khata',
            'problems' => 'Due amounts are hard to track',
            'required_features' => 'Stock, sales and due tracking',
            'budget' => '50,000',
        ]);
    }
}
