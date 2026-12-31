<?php

namespace Database\Factories;

use App\Enums\ActivityType;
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
            'phone' => '017'.fake()->numerify('########'),
            'source' => LeadSource::Facebook,
            'interest' => 'Management System',
            'stage' => LeadStage::New,
        ];
    }

    public function withFollowUp(CarbonInterface $at): static
    {
        return $this->afterCreating(fn (Lead $lead) => $lead->planSchedule(ActivityType::Call, $at));
    }

    public function contacted(): static
    {
        return $this->afterCreating(fn (Lead $lead) => $lead->recordInteraction([
            'type' => ActivityType::Call, 'subject' => 'First call', 'description' => 'Talked', 'happened_at' => now()->subDay(),
        ]));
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
