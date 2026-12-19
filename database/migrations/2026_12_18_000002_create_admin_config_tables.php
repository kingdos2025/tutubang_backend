<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // API 连接（密钥以 Laravel encrypter 密文存储，永不明文下发）
        Schema::create('api_connections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name', 191);
            $table->string('provider', 64)->default('openai');
            $table->string('base_url', 512)->nullable();
            $table->string('default_model', 128)->nullable();
            $table->text('api_key_encrypted')->nullable();
            $table->string('organization_id', 128)->nullable();
            $table->boolean('reverse_proxy')->default(false);
            $table->text('proxy_password_encrypted')->nullable();
            $table->json('headers')->nullable();
            $table->json('options')->nullable();
            $table->enum('status', ['active', 'disabled', 'error'])->default('active');
            $table->unsignedInteger('priority')->default(100);
            $table->timestamp('last_tested_at')->nullable();
            $table->text('test_error')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status']);
        });

        // 生成预设：对应 SillyTavern 的 OpenAI Settings / Preset
        Schema::create('model_presets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('api_connection_id')->nullable();
            $table->string('name', 191);
            $table->string('description', 512)->nullable();
            $table->json('parameters')->nullable();
            $table->json('prompts')->nullable();
            $table->json('prompt_order')->nullable();
            $table->longText('system_prompt')->nullable();
            $table->longText('post_history_instructions')->nullable();
            $table->longText('impersonation_prompt')->nullable();
            $table->string('continue_postfix', 512)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_public')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'is_public']);
        });

        // 可复用提示词模板
        Schema::create('prompt_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name', 191);
            $table->enum('type', ['system', 'user', 'impersonation', 'continue', 'new_chat', 'other'])->default('system');
            $table->longText('content');
            $table->json('variables')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 插件：对应 SillyTavern extensions
        Schema::create('plugins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('code', 191);
            $table->string('name', 191);
            $table->string('version', 32)->nullable();
            $table->string('description', 512)->nullable();
            $table->string('author', 191)->nullable();
            $table->enum('source', ['builtin', 'market', 'local'])->default('builtin');
            $table->json('config')->nullable();
            $table->json('permissions')->nullable();
            $table->string('install_path', 512)->nullable();
            $table->boolean('enabled')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('plugin_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plugin_id');
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->json('settings')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['plugin_id', 'tenant_id']);
        });

        // 支付渠道配置
        Schema::create('payment_channels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('code', 64);
            $table->string('name', 191);
            $table->enum('driver', ['stripe', 'alipay', 'wechat', 'paypal', 'manual'])->default('manual');
            // 加密后的密文不是合法 JSON，使用长文本列保存（见 000009 修正迁移）。
            $table->longText('config_encrypted')->nullable();
            $table->json('currencies')->nullable();
            $table->boolean('enabled')->default(false);
            $table->boolean('sandbox')->default(true);
            $table->unsignedInteger('priority')->default(100);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_channels');
        Schema::dropIfExists('plugin_settings');
        Schema::dropIfExists('plugins');
        Schema::dropIfExists('prompt_templates');
        Schema::dropIfExists('model_presets');
        Schema::dropIfExists('api_connections');
    }
};
