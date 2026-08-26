<?php

namespace Database\Factories;

use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Enums\WorkLocation;
use App\Models\Punch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Punch>
 */
class PunchFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $punchedAt = Carbon::parse(fake()->dateTimeBetween('-1 month', 'now'));

        return [
            'user_id' => User::factory(),
            'type' => PunchType::ClockIn,
            'punched_at' => $punchedAt,
            'work_date' => $punchedAt->copy()->setTimezone('Asia/Tokyo')->toDateString(),
            'source' => PunchSource::Web,
            'work_location' => fake()->randomElement(WorkLocation::cases()),
        ];
    }

    public function type(PunchType $type): static
    {
        return $this->state(fn (array $attributes) => ['type' => $type]);
    }

    public function at(Carbon $punchedAt): static
    {
        return $this->state(fn (array $attributes) => [
            'punched_at' => $punchedAt,
            'work_date' => $punchedAt->copy()->setTimezone('Asia/Tokyo')->toDateString(),
        ]);
    }
}
