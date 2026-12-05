<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_seed_bounced_emails', function (Blueprint $table): void {
            $table->id();
            $table->uuid('workspace_id')->index();
            $table->unsignedBigInteger('workspace_seed_list_id')->nullable()->index();
            $table->string('seed_list_name')->nullable();
            $table->uuid('managed_server_id')->nullable()->index();
            $table->string('server_name')->nullable();
            $table->string('email', 255)->index();
            $table->string('source', 64)->default('clean');
            $table->string('reason', 500)->nullable();
            $table->timestamp('bounced_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_seed_bounced_emails');
    }
};
