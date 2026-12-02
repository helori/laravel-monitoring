<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('monitoring.connection');
    }

    public function up(): void
    {
        Schema::table(config('monitoring.tables.readings'), function (Blueprint $table) {
            // Share of the server used by the app's Postgres database, and requests slower than usage.slow_ms
            $table->float('app_db_cpu_ratio')->nullable();
            $table->unsignedInteger('app_slow_requests')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(config('monitoring.tables.readings'), function (Blueprint $table) {
            $table->dropColumn(['app_db_cpu_ratio', 'app_slow_requests']);
        });
    }
};
