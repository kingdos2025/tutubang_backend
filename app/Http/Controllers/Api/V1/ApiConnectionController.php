<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\ApiConnectionResource;
use App\Models\ApiConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

class ApiConnectionController extends CrudController
{
    protected string $model = ApiConnection::class;

    protected string $resource = ApiConnectionResource::class;

    protected array $filters = ['status', 'provider'];

    protected array $searchable = ['name', 'default_model'];

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'provider' => 'required|string|max:64|in:openai,minimax,anthropic,gemini,opencode,custom',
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

        return $data;
    }

    protected function afterWrite(string $action, $model): void
    {
        event(new ResourceChanged(
            resource: 'api_connections',
            action: $action,
            payload: ['id' => $model->id, 'name' => $model->name, 'provider' => $model->provider],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
        $this->audit('api_connection.'.$action, 'api_connection', $model->id, ['name' => $model->name]);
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
            $response = Http::withToken((string) $connection->api_key_encrypted)
                ->timeout(15)
                ->post($base.'/chat/completions', [
                    'model' => $connection->default_model ?: 'gpt-4o-mini',
                    'messages' => [['role' => 'user', 'content' => 'ping']],
                    'max_tokens' => 1,
                ]);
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
