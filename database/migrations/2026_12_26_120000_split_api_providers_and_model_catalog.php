<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 把「服务商账户 + API Key」从 api_connections 拆到 api_providers，
 * 并新增按 chat / image / tts 分型的服务商模型目录 api_provider_models。
 *
 * api_connections 保留为已添加的模型条目（及其售价），通过 api_provider_id 引用服务商。
 * 迁移会按旧数据自动回填：
 *   - RBQ 的 19 个模型归入同一个 RBQ 服务商（根地址 + 各类型 Base URL）；
 *   - MiniMax 对话、MiniMax 多模态分别归入各自账户；
 *   - 默认 OpenAI 占位连接归入禁用的 OpenAI 服务商；
 *   - 已软删除的旧探测行不生成服务商，仍以 provider_id=NULL 保留在回收站。
 */
return new class extends Migration
{
    private const LEGACY_COLUMNS = [
        'provider',
        'base_url',
        'api_key_encrypted',
        'organization_id',
        'reverse_proxy',
        'proxy_password_encrypted',
        'headers',
        'options',
        'last_tested_at',
        'test_error',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('api_providers')) {
            Schema::create('api_providers', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->string('name', 191);
                // 协议 / 调用适配器：openai / minimax / anthropic / gemini / opencode / rbq / custom
                $table->string('driver', 64)->default('custom');
                // 服务商根地址；各模型类型可用下面的专用 Base URL 覆盖（如 RBQ 对话需要 /v1）。
                $table->string('base_url', 512)->nullable();
                $table->string('chat_base_url', 512)->nullable();
                $table->string('image_base_url', 512)->nullable();
                $table->string('tts_base_url', 512)->nullable();
                $table->text('api_key_encrypted')->nullable();
                $table->string('organization_id', 128)->nullable();
                $table->boolean('reverse_proxy')->default(false);
                $table->text('proxy_password_encrypted')->nullable();
                $table->json('headers')->nullable();
                $table->json('options')->nullable();
                $table->enum('status', ['active', 'disabled', 'error'])->default('active');
                $table->timestamp('last_tested_at')->nullable();
                $table->text('test_error')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('api_provider_models')) {
            Schema::create('api_provider_models', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('api_provider_id');
                $table->string('model_type', 16);
                $table->string('model_id', 128);
                $table->string('label', 191)->nullable();
                $table->json('metadata')->nullable();
                $table->boolean('is_available')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->unique(['api_provider_id', 'model_type', 'model_id'], 'api_provider_model_unique');
                $table->index(['api_provider_id', 'model_type', 'is_available'], 'api_provider_model_lookup');
                $table->foreign('api_provider_id')->references('id')->on('api_providers')->onDelete('cascade');
            });
        }

        if (! Schema::hasColumn('api_connections', 'api_provider_id')) {
            Schema::table('api_connections', function (Blueprint $table): void {
                $table->unsignedBigInteger('api_provider_id')->nullable()->after('tenant_id')->index();
            });
        }

        if (Schema::hasColumn('api_connections', 'provider')) {
            $this->backfillProviders();
        }

        if (Schema::hasColumn('api_connections', 'provider') && DB::getDriverName() === 'mysql') {
            Schema::table('api_connections', function (Blueprint $table): void {
                $table->foreign('api_provider_id', 'api_connections_provider_fk')
                    ->references('id')->on('api_providers');
            });
        }

        $legacy = array_values(array_filter(
            self::LEGACY_COLUMNS,
            fn (string $column): bool => Schema::hasColumn('api_connections', $column),
        ));
        if ($legacy !== []) {
            Schema::table('api_connections', function (Blueprint $table) use ($legacy): void {
                $table->dropColumn($legacy);
            });
        }
    }

    public function down(): void
    {
        Schema::table('api_connections', function (Blueprint $table): void {
            $table->string('provider', 64)->default('openai');
            $table->string('base_url', 512)->nullable();
            $table->text('api_key_encrypted')->nullable();
            $table->string('organization_id', 128)->nullable();
            $table->boolean('reverse_proxy')->default(false);
            $table->text('proxy_password_encrypted')->nullable();
            $table->json('headers')->nullable();
            $table->json('options')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->text('test_error')->nullable();
        });

        if (Schema::hasTable('api_providers')) {
            DB::table('api_connections')->whereNotNull('api_provider_id')->orderBy('id')
                ->chunkById(100, function ($rows): void {
                    foreach ($rows as $row) {
                        $provider = DB::table('api_providers')->find($row->api_provider_id);
                        if (! $provider) {
                            continue;
                        }
                        $base = match ($row->model_type) {
                            'image' => $provider->image_base_url ?: $provider->base_url,
                            'tts' => $provider->tts_base_url ?: $provider->base_url,
                            default => $provider->chat_base_url ?: $provider->base_url,
                        };
                        DB::table('api_connections')->where('id', $row->id)->update([
                            'provider' => $provider->driver,
                            'base_url' => $base,
                            'api_key_encrypted' => $provider->api_key_encrypted,
                            'organization_id' => $provider->organization_id,
                            'reverse_proxy' => $provider->reverse_proxy,
                            'proxy_password_encrypted' => $provider->proxy_password_encrypted,
                            'headers' => $provider->headers,
                            'options' => $provider->options,
                            'last_tested_at' => $provider->last_tested_at,
                            'test_error' => $provider->test_error,
                        ]);
                    }
                });
        }

        if (DB::getDriverName() === 'mysql' && Schema::hasColumn('api_connections', 'api_provider_id')) {
            Schema::table('api_connections', function (Blueprint $table): void {
                $table->dropForeign('api_connections_provider_fk');
            });
        }
        if (Schema::hasColumn('api_connections', 'api_provider_id')) {
            Schema::table('api_connections', function (Blueprint $table): void {
                $table->dropIndex('api_connections_api_provider_id_index');
            });
            Schema::table('api_connections', function (Blueprint $table): void {
                $table->dropColumn('api_provider_id');
            });
        }

        Schema::dropIfExists('api_provider_models');
        Schema::dropIfExists('api_providers');
    }

    private function backfillProviders(): void
    {
        $rows = DB::table('api_connections')->whereNull('deleted_at')->orderBy('id')->get();
        $groups = [];
        foreach ($rows as $row) {
            $driver = (string) ($row->provider ?: 'custom');
            if ($driver === 'rbq') {
                $key = 'rbq';
            } else {
                $key = hash('sha256', json_encode([
                    $driver,
                    (string) ($row->base_url ?? ''),
                    (string) ($row->api_key_encrypted ?? ''),
                ]));
            }
            $groups[$key][] = $row;
        }

        $now = now();
        $usedNames = [];
        foreach ($groups as $key => $group) {
            $first = $group[0];
            $driver = (string) ($first->provider ?: 'custom');
            $types = array_values(array_unique(array_map(fn ($row) => (string) $row->model_type, $group)));
            sort($types);

            $base = (string) ($first->base_url ?? '');
            $chatBase = $driver === 'rbq' ? 'https://gnai.rbq.my/v1' : null;
            $imageBase = $driver === 'rbq' ? 'https://gnai.rbq.my' : null;
            $ttsBase = $driver === 'rbq' ? 'https://gnai.rbq.my' : null;

            if ($driver === 'rbq') {
                $name = 'RBQ';
                $base = 'https://gnai.rbq.my';
                $options = json_encode([
                    'backup_base_url' => 'https://gnai2.rbq.my',
                    'backup_chat_base_url' => 'https://gnai2.rbq.my/v1',
                    'docs' => 'https://gnai.rbq.my/tutorial',
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } else {
                foreach ($group as $row) {
                    $type = (string) $row->model_type;
                    $candidate = (string) ($row->base_url ?? '');
                    if ($type === 'chat' && $chatBase === null) {
                        $chatBase = $candidate;
                    }
                    if ($type === 'image' && $imageBase === null) {
                        $imageBase = $candidate;
                    }
                    if ($type === 'tts' && $ttsBase === null) {
                        $ttsBase = $candidate;
                    }
                }
                $base = $base ?: ($chatBase ?: ($imageBase ?: $ttsBase));
                $name = match ($driver) {
                    'minimax' => $types === ['chat'] ? 'MiniMax 对话' : (in_array('chat', $types, true) ? 'MiniMax' : 'MiniMax 多模态'),
                    'openai' => 'OpenAI',
                    'opencode' => 'OpenCode',
                    'anthropic' => 'Anthropic',
                    'gemini' => 'Gemini',
                    default => (string) $first->name,
                };
                $options = null;
                foreach ($group as $row) {
                    if (! blank($row->options)) {
                        $options = (string) $row->options;
                        break;
                    }
                }
            }

            $uniqueName = $name;
            $suffix = 2;
            while (isset($usedNames[$uniqueName])) {
                $uniqueName = $name.' '.$suffix++;
            }
            $usedNames[$uniqueName] = true;

            $statuses = array_unique(array_map(fn ($row) => (string) $row->status, $group));
            $status = in_array('active', $statuses, true) ? 'active' : (in_array('error', $statuses, true) ? 'error' : 'disabled');

            $apiKey = null;
            $organizationId = null;
            $reverseProxy = false;
            $proxyPassword = null;
            $headers = null;
            $lastTestedAt = null;
            $testError = null;
            $createdBy = null;
            foreach ($group as $row) {
                if ($apiKey === null && ! blank($row->api_key_encrypted)) {
                    $apiKey = (string) $row->api_key_encrypted;
                }
                if ($organizationId === null && ! blank($row->organization_id)) {
                    $organizationId = (string) $row->organization_id;
                }
                if ($headers === null && ! blank($row->headers) && $headers !== 'null') {
                    $headers = (string) $row->headers;
                }
                $reverseProxy = $reverseProxy || (bool) $row->reverse_proxy;
                if ($proxyPassword === null && ! blank($row->proxy_password_encrypted)) {
                    $proxyPassword = (string) $row->proxy_password_encrypted;
                }
                if ($row->last_tested_at && ($lastTestedAt === null || strtotime((string) $row->last_tested_at) > strtotime($lastTestedAt))) {
                    $lastTestedAt = (string) $row->last_tested_at;
                    $testError = $row->test_error !== null ? (string) $row->test_error : null;
                }
                if ($createdBy === null && $row->created_by !== null) {
                    $createdBy = (int) $row->created_by;
                }
            }

            $providerId = DB::table('api_providers')->insertGetId([
                'tenant_id' => $first->tenant_id,
                'name' => $uniqueName,
                'driver' => $driver,
                'base_url' => $base !== '' ? rtrim($base, '/') : null,
                'chat_base_url' => \is_string($chatBase) && $chatBase !== '' ? rtrim($chatBase, '/') : null,
                'image_base_url' => \is_string($imageBase) && $imageBase !== '' ? rtrim($imageBase, '/') : null,
                'tts_base_url' => \is_string($ttsBase) && $ttsBase !== '' ? rtrim($ttsBase, '/') : null,
                'api_key_encrypted' => $apiKey,
                'organization_id' => $organizationId,
                'reverse_proxy' => $reverseProxy,
                'proxy_password_encrypted' => $proxyPassword,
                'headers' => $headers,
                'options' => $options,
                'status' => $status,
                'last_tested_at' => $lastTestedAt,
                'test_error' => $testError,
                'created_by' => $createdBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $orders = [];
            $seenCatalog = [];
            foreach ($group as $row) {
                $type = (string) $row->model_type;
                $modelId = trim((string) ($row->default_model ?? ''));
                if ($modelId === '') {
                    $modelId = match ($type) {
                        'image' => 'image-01',
                        'tts' => 'speech-2.8-hd',
                        default => 'gpt-4o-mini',
                    };
                }
                $catalogKey = $type."\0".$modelId;
                if (! isset($seenCatalog[$catalogKey])) {
                    $seenCatalog[$catalogKey] = true;
                    $orders[$type] = ($orders[$type] ?? 0) + 1;
                    $rawMeta = $row->options ?? null;
                    $metadata = null;
                    if (is_string($rawMeta) && trim($rawMeta) !== '' && trim($rawMeta) !== 'null') {
                        $decoded = json_decode($rawMeta, true);
                        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                            $metadata = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        }
                    }
                    DB::table('api_provider_models')->insert([
                        'api_provider_id' => $providerId,
                        'model_type' => $type,
                        'model_id' => $modelId,
                        'label' => $modelId,
                        'metadata' => $metadata,
                        'is_available' => true,
                        'sort_order' => $orders[$type],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                DB::table('api_connections')->where('id', $row->id)->update([
                    'api_provider_id' => $providerId,
                ]);
            }
        }
    }
};
