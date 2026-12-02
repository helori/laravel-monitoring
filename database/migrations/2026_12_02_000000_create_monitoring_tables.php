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
        Schema::create(config('monitoring.tables.readings'), function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->timestamp('created_at')->index();

            // CPU: load average (1 min) relative to the cores, and real use sampled over 1 s
            $table->unsignedSmallInteger('cpu_cores')->nullable();
            $table->float('cpu_load')->nullable();
            $table->float('cpu_ratio')->nullable();
            $table->float('cpu_usage_ratio')->nullable();
            $table->float('disk_wait_ratio')->nullable();

            $table->unsignedBigInteger('ram_total')->nullable();
            $table->unsignedBigInteger('ram_used')->nullable();
            $table->float('ram_ratio')->nullable();

            $table->unsignedBigInteger('disk_total')->nullable();
            $table->unsignedBigInteger('disk_used')->nullable();
            $table->float('disk_ratio')->nullable();

            $table->unsignedBigInteger('postgres_ram_used')->nullable();
            $table->float('postgres_ram_ratio')->nullable();
            $table->unsignedInteger('postgres_connections')->nullable();
            $table->unsignedInteger('postgres_max_connections')->nullable();
        });

        Schema::create(config('monitoring.tables.sizes'), function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->timestamp('created_at')->index();
            // {"storage": bytes, ...} and {"pgsql": bytes, ...}
            $table->json('folders')->nullable();
            $table->json('databases')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('monitoring.tables.readings'));
        Schema::dropIfExists(config('monitoring.tables.sizes'));
    }
};
