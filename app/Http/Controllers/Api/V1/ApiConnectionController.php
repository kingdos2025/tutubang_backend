<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\ApiConnectionResource;
use App\Models\ApiConnection;
use App\Services\MiniMaxMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class ApiConnectionController extends CrudController
{
    protected string $model = ApiConnection::class;

    protected string $resource = ApiConnectionResource::class;

    protected array $filters = ['status', 'provider', 'model_type'];

    protected array $searchable = ['name', 'default_model'];

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'provider' => 'required|string|max:64|in:openai,minimax,anthropic,gemini,opencode,custom',
            'model_type' => 'sometimes|required|string|in:chat,image,tts',
            'base_url' => 'nullable|url|max:512',
            'default_model' => 'nullable|string|max:128',
            'api_key' => 'nullable|string',
            'organization_id' => 'nullable|string|max:128',
            'reverse_proxy' => 'nullable|boolean',
            'proxy_password' => 'nullable|string',
            'headers' => 'nullable|array',
            'options' => 'nullable|array',
            'status' => 'nullable|in:active,disabled,error',
            'priority' => 'nullable|integer',
            'input_price' => 'nullable|numeric|min:0|max:1000000',
            'output_price' => 'nullable|numeric|min:0|max:1000000',
            'cache_read_price' => 'nullable|numeric|min:0|max:1000000',
            'cache_write_price' => 'nullable|numeric|min:0|max:1000000',
            'unit_price' => 'nullable|numeric|min:0|max:1000000',
            'unit_seconds' => 'nullable|integer|min:1|max:3600',
            'billing_enabled' => 'nullable|boolean',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }

    protected function authorizeRead(): void
    {
        $this->requireAdmin();
    }

    protected function authorizeWrite(): void
    {
        $this->requireAdmin();
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);

        if ($action === 'store' && empty($data['model_type'])) {
            $data['model_type'] = ApiConnection::TYPE_CHAT;
        }
        if (array_key_exists('api_key', $data)) {
            $data['api_key_encrypted'] = $data['api_key'];
            unset($data['api_key']);
        }
        if (array_key_exists('proxy_password', $data)) {
            $data['proxy_password_encrypted'] = $data['proxy_password'];
            unset($data['proxy_password']);
        }
        if ($this->user()) {
            $data['created_by'] = $this->user()->id;
        }

        // 计费字段挂在模型连接上：启用计费且连接处于启用状态时，必须填好该类型的收费价
        $id = $action === 'update' ? (int) request()->route('api_connection') : null;
        $existing = $id ? $this->query()->find($id) : null;
        $type = (string) ($data['model_type'] ?? $existing?->model_type ?? ApiConnection::TYPE_CHAT);
        $status = (string) ($data['status'] ?? $existing?->status ?? 'active');
        $billingEnabled = array_key_exists('billing_enabled', $data)
            ? (bool) $data['billing_enabled']
            : (bool) ($existing?->billing_enabled ?? true);
        $pick = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : $existing?->{$key};

        if ($billingEnabled && $status === 'active') {
            if ($type === ApiConnection::TYPE_CHAT) {
                $input = $pick('input_price');
                $output = $pick('output_price');
                if (! is_numeric($input) || (float) $input <= 0) {
                    throw ValidationException::withMessages([
                        'input_price' => ['启用计费的对话模型必须填写大于 0 的输入收费价（USD / 百万 tokens）'],
                    ]);
                }
                if (! is_numeric($output) || (float) $output <= 0) {
                    throw ValidationException::withMessages([
                        'output_price' => ['启用计费的对话模型必须填写大于 0 的输出收费价（USD / 百万 tokens）'],
                    ]);
                }
            } elseif ($type === ApiConnection::TYPE_IMAGE) {
                $unitPrice = $pick('unit_price');
                if (! is_numeric($unitPrice) || (float) $unitPrice <= 0) {
                    throw ValidationException::withMessages([
                        'unit_price' => ['启用计费的生图模型必须填写大于 0 的每张收费价（USD / 张）'],
                    ]);
                }
            } else {
                $unitPrice = $pick('unit_price');
                $unitSeconds = $pick('unit_seconds');
                if (! is_numeric($unitPrice) || (float) $unitPrice <= 0) {
                    throw ValidationException::withMessages([
                        'unit_price' => ['启用计费的 TTS 模型必须填写大于 0 的该时长收费价（USD）'],
                    ]);
                }
                if (! is_numeric($unitSeconds) || (int) $unitSeconds < 1) {
                    throw ValidationException::withMessages([
                        'unit_seconds' => ['请填写大于等于 1 的计费时长（秒）'],
                    ]);
                }
            }
        }

        return $data;
    }

    protected function afterWrite(string $action, $model): void
    {
        event(new ResourceChanged(
            resource: 'api_connections',
            action: $action,
            payload: [
                'id' => $model->id,
                'name' => $model->name,
                'provider' => $model->provider,
                'model_type' => $model->model_type,
            ],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
        $this->audit('api_connection.'.$action, 'api_connection', $model->id, [
            'name' => $model->name,
            'model_type' => $model->model_type,
        ]);
    }

    public function test(int $id): JsonResponse
    {
        $this->requireAdmin();
        $connection = $this->query()->findOrFail($id);
        $base = rtrim((string) $connection->base_url, '/');

        if (! $base) {
            return $this->fail('未配置 base_url', 422);
        }

        try {
            $isMedia = in_array($connection->model_type, [ApiConnection::TYPE_IMAGE, ApiConnection::TYPE_TTS], true);
            $token = trim((string) $connection->api_key_encrypted);
            if ($isMedia && $token === '') {
                // 生图 / TTS 模型连接可留空密钥，沿用服务端 .env 的 MINIMAX_API_KEY
                $token = trim((string) config('services.minimax.api_key', ''));
            }
            if ($token === '') {
                return $this->fail('未配置 API Key（连接与服务端 MINIMAX_API_KEY 均为空）', 422);
            }
            $request = Http::withToken($token)->timeout(15);

            if ($isMedia) {
                if ($ca = MiniMaxMediaService::caBundle()) {
                    $request = $request->withOptions(['verify' => $ca]);
                }
                // MiniMax 多模态接口根地址不带 /v1；用模型列表做低成本鉴权与连通性检查。
                $base = rtrim((string) preg_replace('#/v1$#i', '', $base), '/');
                $response = $request->acceptJson()->get($base.'/v1/models');
            } else {
                $response = $request->post($base.'/chat/completions', [
                    'model' => $connection->default_model ?: 'gpt-4o-mini',
                    'messages' => [['role' => 'user', 'content' => 'ping']],
                    'max_tokens' => 1,
                ]);
            }
            $ok = $response->successful();
            $connection->forceFill([
                'last_tested_at' => now(),
                'status' => $ok ? 'active' : 'error',
                'test_error' => $ok ? null : substr($response->body(), 0, 500),
            ])->save();

            return $this->success(['ok' => $ok, 'status' => $response->status()], $ok ? '连接正常' : '连接失败', $ok ? 200 : 422);
        } catch (\Throwable $e) {
            $connection->forceFill([
                'last_tested_at' => now(),
                'status' => 'error',
                'test_error' => substr($e->getMessage(), 0, 500),
            ])->save();

            return $this->fail('连接异常: '.$e->getMessage(), 422);
        }
    }
}
