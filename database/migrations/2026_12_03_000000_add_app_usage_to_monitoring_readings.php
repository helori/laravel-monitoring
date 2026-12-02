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
            // Resources used by the app itself since the previous reading (see Usage)
            $table->float('app_cpu_time')->nullable();
            $table->float('app_cpu_ratio')->nullable();
            $table->unsignedInteger('app_requests')->nullable();
            $table->unsignedInteger('app_jobs')->nullable();
            $table->unsignedInteger('app_commands')->nullable();
            $table->float('app_response_time')->nullable();
            $table->unsignedBigInteger('app_memory_peak')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(config('monitoring.tables.readings'), function (Blueprint $table) {
            $table->dropColumn(['app_cpu_time', 'app_cpu_ratio', 'app_requests', 'app_jobs', 'app_commands', 'app_response_time', 'app_memory_peak']);
        });
    }
};
