<?php

namespace Database\Factories;

use App\Models\Closing;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Closing>
 */
class ClosingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'year_month' => fake()->unique()->date('Y-m'),
            'closed_at' => now(),
            'closed_by' => User::factory()->admin(),
        ];
    }

    public function reopenedBy(User $admin): static
    {
        return $this->state(fn (array $attributes) => [
            'reopened_at' => now()->addMinute(),
            'reopened_by' => $admin->id,
        ]);
    }
}
