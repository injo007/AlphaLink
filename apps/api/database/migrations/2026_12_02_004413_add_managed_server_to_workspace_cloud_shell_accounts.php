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
        Schema::table('workspace_cloud_shell_accounts', function (Blueprint $table) {
            $table->foreignUuid('managed_server_id')->nullable();
            $table->foreign(['workspace_id', 'managed_server_id'], 'cloud_shell_server_scope_fk')
                ->references(['workspace_id', 'id'])->on('managed_servers')->restrictOnDelete();
            $table->index(['workspace_id', 'managed_server_id'], 'cloud_shell_server_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('workspace_cloud_shell_accounts', function (Blueprint $table) {
            $table->dropForeign('cloud_shell_server_scope_fk');
            $table->dropIndex('cloud_shell_server_idx');
            $table->dropColumn('managed_server_id');
        });
    }
};
