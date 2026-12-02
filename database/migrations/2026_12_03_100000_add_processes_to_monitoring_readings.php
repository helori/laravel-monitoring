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
            // [{label, cpu_ratio, count}]: the programs that used the CPU since the previous reading
            $table->json('processes')->nullable();
            // [{database, count, longest}]: queries running for more than a minute
            $table->json('long_queries')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(config('monitoring.tables.readings'), function (Blueprint $table) {
            $table->dropColumn(['processes', 'long_queries']);
        });
    }
};
