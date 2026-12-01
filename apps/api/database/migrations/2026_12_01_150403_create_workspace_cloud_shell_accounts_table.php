<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('workspace_cloud_shell_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('google_subject', 255);
            $table->string('email', 255);
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestampTz('token_expires_at')->nullable();
            $table->string('authorization_status', 24)->default('authorized');
            $table->string('environment_state', 24)->default('unknown');
            $table->timestampTz('environment_observed_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestampsTz();
            $table->unique(['workspace_id', 'google_subject'], 'cloud_shell_workspace_identity_unique');
            $table->index(['workspace_id', 'user_id', 'authorization_status'], 'cloud_shell_account_owner_status_idx');
        });

        Schema::create('workspace_cloud_shell_account_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('workspace_cloud_shell_accounts')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('event', 48);
            $table->string('status', 32);
            $table->string('error_code', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['workspace_id', 'actor_user_id', 'created_at'], 'cloud_shell_event_owner_created_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workspace_cloud_shell_account_events');
        Schema::dropIfExists('workspace_cloud_shell_accounts');
    }
};
