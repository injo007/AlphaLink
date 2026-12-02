<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_cloud_shell_accounts', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'id'], 'cloud_shell_account_workspace_id_uq');
        });

        Schema::create('workspace_cloud_shell_test_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('account_id');
            $table->foreignUuid('managed_server_id');
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->char('recipient_sha256', 64);
            $table->char('message_sha256', 64);
            $table->char('idempotency_key_hash', 64)->unique();
            $table->string('status', 32)->default('reserved');
            $table->unsignedSmallInteger('smtp_reply_code')->nullable();
            $table->timestampTz('outbound_claimed_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->foreign(['workspace_id', 'account_id'], 'cs_attempt_account_scope_fk')
                ->references(['workspace_id', 'id'])->on('workspace_cloud_shell_accounts')->restrictOnDelete();
            $table->foreign(['workspace_id', 'managed_server_id'], 'cs_attempt_server_scope_fk')
                ->references(['workspace_id', 'id'])->on('managed_servers')->restrictOnDelete();
            $table->index(['workspace_id', 'account_id', 'status'], 'cs_attempt_account_status_idx');
            $table->index(['workspace_id', 'managed_server_id', 'status'], 'cs_attempt_server_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_cloud_shell_test_attempts');
        Schema::table('workspace_cloud_shell_accounts', function (Blueprint $table): void {
            $table->dropUnique('cloud_shell_account_workspace_id_uq');
        });
    }
};
