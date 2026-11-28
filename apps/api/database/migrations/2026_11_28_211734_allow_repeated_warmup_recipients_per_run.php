<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warmup_send_recipients', function (Blueprint $table): void {
            $table->dropUnique('warmup_send_recipient_hash_uq');
            $table->index(['send_run_id', 'recipient_sha256'], 'warmup_send_recipient_hash_idx');
        });
    }

    public function down(): void
    {
        Schema::table('warmup_send_recipients', function (Blueprint $table): void {
            $table->dropIndex('warmup_send_recipient_hash_idx');
            $table->unique(['send_run_id', 'recipient_sha256'], 'warmup_send_recipient_hash_uq');
        });
    }
};
