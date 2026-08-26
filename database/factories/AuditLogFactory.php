<?php

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'actor_id' => User::factory(),
            'action' => 'punch.created',
            'auditable_type' => 'punch',
            'auditable_id' => 1,
            'before' => null,
            'after' => ['type' => 'clock_in'],
            'created_at' => now(),
        ];
    }
}
