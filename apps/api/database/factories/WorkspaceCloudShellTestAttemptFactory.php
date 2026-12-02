<?php

namespace Database\Factories;

use App\Models\WorkspaceCloudShellTestAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkspaceCloudShellTestAttempt>
 */
class WorkspaceCloudShellTestAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'recipient_sha256' => hash('sha256', fake()->unique()->safeEmail()),
            'message_sha256' => hash('sha256', fake()->unique()->sentence()),
            'idempotency_key_hash' => hash('sha256', fake()->unique()->uuid()),
            'status' => WorkspaceCloudShellTestAttempt::STATUS_RESERVED,
        ];
    }
}
