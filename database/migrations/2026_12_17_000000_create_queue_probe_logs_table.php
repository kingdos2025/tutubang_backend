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
        if (Schema::hasTable('queue_probe_logs')) {
            return;
        }

        Schema::create('queue_probe_logs', function (Blueprint $table) {
            $table->id();
            $table->string('tag')->index();
            $table->string('connection');
            $table->string('trigger_pid')->nullable();
            $table->string('worker_pid')->nullable();
            $table->string('executed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('queue_probe_logs');
    }
};
