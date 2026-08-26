<?php

namespace Database\Factories;

use App\Enums\CorrectionRequestStatus;
use App\Models\CorrectionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CorrectionRequest>
 */
class CorrectionRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'work_date' => fake()->dateTimeBetween('-1 month', 'now')->format('Y-m-d'),
            'before_punches' => [],
            'after_punches' => [
                ['type' => 'clock_in', 'punched_at' => '09:00', 'work_location' => 'office'],
                ['type' => 'clock_out', 'punched_at' => '18:00', 'work_location' => 'office'],
            ],
            'reason' => fake()->sentence(),
            'status' => CorrectionRequestStatus::Pending,
        ];
    }

    public function approvedBy(User $reviewer): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CorrectionRequestStatus::Approved,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
        ]);
    }

    public function rejectedBy(User $reviewer, string $comment = ''): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => CorrectionRequestStatus::Rejected,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_comment' => $comment,
        ]);
    }
}
