<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * 旧加密列每次重新加密都会产生不同密文，即使明文是同一把 API Key。
 * 服务商拆分迁移因此可能为同一账号生成多个 api_providers 行；本迁移按
 * driver + 各类型 Base URL + 解密后的 Key 指纹归并重复账户，并保留最早上报的那一行。
 *
 * 这是纯数据归并迁移：若同一服务商下存在重复的在售模型条目，会保守跳过该组，不删除任何模型配置。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('api_providers')) {
            return;
        }

        $groups = [];
        foreach (DB::table('api_providers')->whereNull('deleted_at')->orderBy('id')->get() as $provider) {
            $fingerprint = $this->keyFingerprint($provider->api_key_encrypted);
            $groupKey = hash('sha256', json_encode([
                $provider->tenant_id,
                $provider->driver,
                rtrim((string) $provider->base_url, '/'),
                rtrim((string) $provider->chat_base_url, '/'),
                rtrim((string) $provider->image_base_url, '/'),
                rtrim((string) $provider->tts_base_url, '/'),
                $fingerprint,
            ]));
            $groups[$groupKey][] = $provider;
        }

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $keep = array_shift($group);
            $used = [];
            foreach (DB::table('api_connections')->where('api_provider_id', $keep->id)->get(['model_type', 'default_model']) as $row) {
                $used[$row->model_type."\0".$row->default_model] = true;
            }

            foreach ($group as $duplicate) {
                $duplicateConnections = DB::table('api_connections')->where('api_provider_id', $duplicate->id)->get(['model_type', 'default_model']);
                $hasConflict = false;
                foreach ($duplicateConnections as $row) {
                    if (isset($used[$row->model_type."\0".$row->default_model])) {
                        $hasConflict = true;
                        break;
                    }
                }
                if ($hasConflict) {
                    continue;
                }

                foreach ($duplicateConnections as $row) {
                    $used[$row->model_type."\0".$row->default_model] = true;
                }

                // 同一服务商、同一类型、同一模型 ID 的目录行只留一条，其余移到保留账户下。
                foreach (DB::table('api_provider_models')->where('api_provider_id', $duplicate->id)->orderBy('id')->get() as $catalogRow) {
                    $existing = DB::table('api_provider_models')
                        ->where('api_provider_id', $keep->id)
                        ->where('model_type', $catalogRow->model_type)
                        ->where('model_id', $catalogRow->model_id)
                        ->first();
                    if ($existing) {
                        DB::table('api_provider_models')->where('id', $catalogRow->id)->delete();
                    } else {
                        DB::table('api_provider_models')->where('id', $catalogRow->id)->update(['api_provider_id' => $keep->id]);
                    }
                }

                DB::table('api_connections')->where('api_provider_id', $duplicate->id)->update(['api_provider_id' => $keep->id]);

                $fill = [];
                foreach (['api_key_encrypted', 'organization_id', 'proxy_password_encrypted', 'headers', 'options', 'last_tested_at'] as $column) {
                    if (blank($keep->{$column}) && filled($duplicate->{$column})) {
                        $fill[$column] = $duplicate->{$column};
                    }
                }
                if ($fill !== []) {
                    DB::table('api_providers')->where('id', $keep->id)->update($fill);
                }
                DB::table('api_providers')->where('id', $duplicate->id)->delete();
            }
        }
    }

    public function down(): void
    {
        // 重复账户归并是修正步骤，无法可靠还原原行的随机密文，故不回滚。
    }

    private function keyFingerprint(?string $raw): string
    {
        if (blank($raw)) {
            return 'none';
        }
        try {
            $plain = Crypt::decryptString((string) $raw);
        } catch (\Throwable) {
            // 兼容异常数据：无法解密时按原值区分，绝不把不同明文误合并。
            $plain = 'undecryptable:'.(string) $raw;
        }

        return hash('sha256', $plain);
    }
};
