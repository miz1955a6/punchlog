<?php

namespace Database\Factories;

use App\Models\Assignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Assignment>
 */
class AssignmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'client_name' => fake()->company(),
            'starts_on' => fake()->dateTimeBetween('-6 months', '-1 month')->format('Y-m-d'),
            'ends_on' => null,
            'settlement_min_hours' => 140,
            'settlement_max_hours' => 180,
        ];
    }
}
