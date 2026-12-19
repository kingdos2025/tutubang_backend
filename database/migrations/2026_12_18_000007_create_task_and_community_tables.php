<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('code', 64);
            $table->string('group_name', 64)->nullable();
            $table->string('title', 191);
            $table->text('description')->nullable();
            $table->enum('period', ['daily', 'weekly', 'once', 'milestone'])->default('daily');
            $table->enum('trigger_type', ['sign_in', 'chat_count', 'publish_card', 'like_card', 'invite', 'heat', 'telegram', 'manual'])->default('manual');
            $table->json('trigger_config')->nullable();
            $table->unsignedInteger('target_value')->default(1);
            $table->enum('reward_asset', ['coins', 'diamonds'])->default('coins');
            $table->unsignedBigInteger('reward_amount')->default(0);
            $table->boolean('vip_only')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('user_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('task_id');
            $table->string('period_key', 32)->default('once');
            $table->unsignedInteger('progress')->default(0);
            $table->unsignedInteger('target_value')->default(1);
            $table->enum('status', ['progress', 'claim', 'claimed', 'expired'])->default('progress');
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'task_id', 'period_key'], 'user_task_unique');
            $table->index(['user_id', 'period_key']);
        });

        Schema::create('user_follows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('target_user_id');
            $table->timestamps();

            $table->unique(['user_id', 'target_user_id']);
        });

        Schema::create('user_favorites', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('character_id');
            $table->timestamps();

            $table->unique(['user_id', 'character_id']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->string('type', 64);
            $table->string('title', 191);
            $table->text('content')->nullable();
            $table->json('data')->nullable();
            $table->enum('channel', ['in_app', 'telegram', 'email'])->default('in_app');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'read_at']);
        });

        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('action', 128);
            $table->string('target_type', 64)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->json('payload')->nullable();
            $table->string('ip', 64)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('user_favorites');
        Schema::dropIfExists('user_follows');
        Schema::dropIfExists('user_tasks');
        Schema::dropIfExists('tasks');
    }
};
