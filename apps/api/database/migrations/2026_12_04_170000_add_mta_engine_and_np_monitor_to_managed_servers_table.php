<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->string('mta_engine', 16)->default('pmta')->after('is_installed');
            $table->unsignedInteger('np_monitor_port')->nullable()->after('mta_engine');
            $table->text('np_monitor_token')->nullable()->after('np_monitor_port');
        });
    }

    public function down(): void
    {
        Schema::table('managed_servers', function (Blueprint $table): void {
            $table->dropColumn(['mta_engine', 'np_monitor_port', 'np_monitor_token']);
        });
    }
};
