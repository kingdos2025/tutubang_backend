<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 后台直接填写“用户最终收费单价”（USD）。计费不再二次乘倍率。
        // chat：input_price / output_price 为 USD / 1M tokens；image：unit_price 为每张 USD；tts：unit_price 为每千字符 USD。
        Schema::create('ai_model_prices', function (Blueprint $table) {
            $table->id();
            $table->string('model_type', 16)->default('chat');
            $table->string('model', 128);
            $table->string('provider', 64)->nullable();
            $table->decimal('input_price', 16, 6)->nullable();
            $table->decimal('output_price', 16, 6)->nullable();
            $table->decimal('cache_read_price', 16, 6)->nullable();
            $table->decimal('cache_write_price', 16, 6)->nullable();
            $table->decimal('unit_price', 16, 6)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 512)->nullable();
            $table->timestamps();

            $table->unique(['model_type', 'model'], 'ai_model_prices_type_model_unique');
        });

        Schema::create('ai_billing_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('purpose', 32)->default('chat');
            $table->string('provider', 64)->nullable();
            $table->string('model', 128);
            $table->string('model_type', 16)->default('chat');
            $table->unsignedBigInteger('api_connection_id')->nullable();
            $table->unsignedBigInteger('chat_session_id')->nullable();
            $table->unsignedBigInteger('chat_message_id')->nullable();
            $table->unsignedBigInteger('message_creation_id')->nullable();
            $table->unsignedBigInteger('image_generation_id')->nullable();
            $table->unsignedBigInteger('voice_generation_id')->nullable();
            $table->string('request_key', 191)->unique();
            $table->string('status', 16)->default('held');
            $table->string('usage_source', 16)->nullable();
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('cached_input_tokens')->default(0);
            $table->unsignedBigInteger('cache_write_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('reasoning_tokens')->default(0);
            $table->unsignedBigInteger('total_tokens')->default(0);
            $table->decimal('unit_count', 14, 6)->default(0);
            $table->string('unit_label', 16)->nullable();
            $table->json('pricing_snapshot')->nullable();
            $table->decimal('raw_points', 20, 6)->default(0);
            $table->unsignedBigInteger('rounded_points')->default(0);
            $table->unsignedBigInteger('charged_coins')->default(0);
            $table->unsignedBigInteger('charged_diamonds')->default(0);
            $table->unsignedBigInteger('held_coins')->default(0);
            $table->unsignedBigInteger('held_diamonds')->default(0);
            $table->json('hold_allocations')->nullable();
            $table->unsignedBigInteger('uncovered_points')->default(0);
            $table->decimal('revenue_usd', 16, 6)->default(0);
            $table->string('error', 1000)->nullable();
            $table->timestamp('held_at')->nullable();
            $table->timestamp('hold_expires_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'ai_billing_records_user_status_idx');
            $table->index(['status', 'hold_expires_at'], 'ai_billing_records_hold_expiry_idx');
            $table->index(['chat_session_id', 'id'], 'ai_billing_records_session_idx');
        });

        // 金币按发放批次管理：每次发放独立计算 30 天到期时间，扣款按最早到期批次 FEFO。
        Schema::create('coin_lots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('source_type', 64)->nullable();
            $table->string('source_id', 128)->nullable();
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->unsignedBigInteger('granted_amount');
            $table->unsignedBigInteger('remaining_amount');
            $table->unsignedBigInteger('locked_amount')->default(0);
            $table->timestamp('granted_at')->nullable();
            $table->timestamp('expires_at');
            $table->string('status', 16)->default('active');
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at'], 'coin_lots_user_status_expiry_idx');
        });

        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->string('idempotency_key', 191)->nullable()->unique()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table): void {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
        Schema::dropIfExists('coin_lots');
        Schema::dropIfExists('ai_billing_records');
        Schema::dropIfExists('ai_model_prices');
    }
};
