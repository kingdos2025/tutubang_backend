<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Models\ApiConnection;
use App\Models\ImagePromptSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * 生图提示词编译模型来源设置（管理员）。
 */
class ImagePromptSettingController extends ApiController
{
    public function show(): JsonResponse
    {
        $this->requireAdmin();

        return $this->success($this->payload($this->currentSetting()));
    }

    public function update(Request $request): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate([
            'follow_chat_model' => ['required', 'boolean'],
            'api_connection_id' => ['nullable', 'integer'],
            'model' => ['nullable', 'string', 'max:128'],
        ]);

        $follow = (bool) $data['follow_chat_model'];
        $connectionId = isset($data['api_connection_id']) && $data['api_connection_id'] !== null
            ? (int) $data['api_connection_id']
            : null;
        $model = trim((string) ($data['model'] ?? ''));

        if (! $follow) {
            $errors = [];
            if (! $connectionId) {
                $errors['api_connection_id'] = ['关闭“跟随当前模型”后，必须选择一个自定义对话模型连接。'];
            }
            if ($model === '') {
                $errors['model'] = ['关闭“跟随当前模型”后，必须填写自定义模型名称。'];
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        $connection = null;
        if (! $follow && $connectionId) {
            $connection = ApiConnection::query()->with('apiProvider')->find($connectionId);
            if (! $connection
                || $connection->model_type !== ApiConnection::TYPE_CHAT
                || $connection->status !== 'active'
                || $connection->apiProvider?->status !== 'active') {
                throw ValidationException::withMessages([
                    'api_connection_id' => ['所选自定义连接不是可用的对话模型连接。'],
                ]);
            }
        }

        $setting = ImagePromptSetting::query()->firstOrNew([
            'tenant_id' => $this->tenantId(),
        ]);
        $setting->follow_chat_model = $follow;
        // 跟随当前模型时仍保留自定义配置，方便下次关闭开关后继续使用。
        if ($connectionId !== null || $setting->api_connection_id !== null) {
            $setting->api_connection_id = $connectionId;
        }
        if ($model !== '' || $setting->model !== null) {
            $setting->model = $model !== '' ? $model : null;
        }
        $setting->save();

        $this->audit('image_prompt_settings.update', 'image_prompt_settings', $setting->id, [
            'follow_chat_model' => $setting->follow_chat_model,
            'api_connection_id' => $setting->api_connection_id,
            'model' => $setting->model,
        ]);

        return $this->success($this->payload($setting), '生图提示词设置已保存');
    }

    protected function currentSetting(): ImagePromptSetting
    {
        $tenantId = $this->tenantId();
        if ($tenantId !== null) {
            $own = ImagePromptSetting::query()->where('tenant_id', $tenantId)->first();
            if ($own) {
                return $own;
            }
        }
        $global = ImagePromptSetting::query()->whereNull('tenant_id')->first();
        if ($global) {
            return $global;
        }

        return new ImagePromptSetting([
            'tenant_id' => $tenantId,
            'follow_chat_model' => true,
            'api_connection_id' => null,
            'model' => (string) config('billing.image_prompt_model', 'deepseek-v4.1-flash'),
        ]);
    }

    /** @return array<string, mixed> */
    protected function payload(ImagePromptSetting $setting): array
    {
        $connection = null;
        if ($setting->api_connection_id) {
            try {
                $connection = ApiConnection::query()->with('apiProvider')->find($setting->api_connection_id);
            } catch (\Throwable) {
                $connection = null;
            }
        }

        return [
            'follow_chat_model' => (bool) ($setting->follow_chat_model ?? true),
            'api_connection_id' => $setting->api_connection_id ? (int) $setting->api_connection_id : null,
            'model' => $setting->model ?: (string) config('billing.image_prompt_model', 'deepseek-v4.1-flash'),
            'connection_name' => $connection?->name,
            'provider_name' => $connection?->apiProvider?->name,
            'connection_default_model' => $connection?->default_model,
            'updated_at' => optional($setting->updated_at)->toISOString(),
            'storage_ready' => Schema::hasTable('image_prompt_settings'),
        ];
    }
}
