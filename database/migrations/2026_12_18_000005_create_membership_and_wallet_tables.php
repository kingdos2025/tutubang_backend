<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('code', 64);
            $table->string('name', 191);
            $table->unsignedInteger('duration_days');
            $table->decimal('price', 10, 2);
            $table->char('currency', 3)->default('USD');
            $table->unsignedBigInteger('bonus_diamonds')->default(0);
            $table->unsignedBigInteger('total_diamonds')->default(0);
            $table->unsignedInteger('daily_coins')->default(0);
            $table->unsignedInteger('bonus_percent')->default(0);
            $table->boolean('hot')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->json('features')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('user_memberships', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('plan_id');
            $table->enum('status', ['active', 'expired', 'cancelled'])->default('active');
            $table->dateTime('started_at');
            $table->dateTime('expires_at');
            $table->boolean('auto_renew')->default(false);
            $table->unsignedBigInteger('order_id')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('wallet_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->char('currency', 3)->default('USD');
            $table->unsignedBigInteger('diamonds')->default(0);
            $table->unsignedBigInteger('coins')->default(0);
            $table->unsignedBigInteger('locked_diamonds')->default(0);
            $table->unsignedBigInteger('locked_coins')->default(0);
            $table->timestamps();
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('wallet_id')->nullable();
            $table->enum('type', ['credit', 'debit']);
            $table->enum('asset', ['diamonds', 'coins']);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after')->nullable();
            $table->enum('reason', ['purchase', 'reward', 'consume', 'refund', 'membership', 'admin_adjust'])->default('reward');
            $table->string('reference_type', 64)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('description', 512)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('wallet_accounts');
        Schema::dropIfExists('user_memberships');
        Schema::dropIfExists('membership_plans');
    }
};
