<?php

namespace Database\Factories;

use App\Models\WorkspaceCloudShellAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkspaceCloudShellAccount>
 */
class WorkspaceCloudShellAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'google_subject' => fake()->unique()->numerify('subject-########'),
            'email' => fake()->unique()->safeEmail(),
            'access_token' => 'synthetic-access-token',
            'refresh_token' => 'synthetic-refresh-token',
            'token_expires_at' => now()->addHour(),
            'authorization_status' => 'authorized',
            'environment_state' => 'unknown',
        ];
    }
}
