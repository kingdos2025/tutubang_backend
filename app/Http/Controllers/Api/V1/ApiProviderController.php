<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\ApiProviderModelResource;
use App\Http\Resources\Api\V1\ApiProviderResource;
use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ApiProviderModel;
use App\Services\MiniMaxMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * AI 服务商账户 + 上游模型目录的管理接口。
 *
 * - API Key / Base URL / 协议驱动存放在 api_providers；
 * - 可添加的模型目录存放在 api_provider_models，按 chat / image / tts 严格分型；
 * - 实际售卖条目仍由 ApiConnectionController 管理，但只引用这里的服务商与目录模型。
 */
class ApiProviderController extends CrudController
{
    protected string $model = ApiProvider::class;

    protected string $resource = ApiProviderResource::class;

    protected array $with = ['catalog'];

    protected array $filters = ['status', 'driver'];

    protected array $searchable = ['name', 'driver', 'base_url'];

    /** @var array<string, array<int, mixed>> */
    protected array $pendingCatalog = [];

    public function __construct()
    {
        $urlRule = 'nullable|url|max:512';
        $modelListRule = 'nullable|array|max:200';
        $modelItemRule = 'string|max:128|distinct';
        $rules = [
            'name' => 'required|string|max:191',
            'driver' => ['required', 'string', 'max:64', Rule::in(ApiProvider::DRIVERS)],
            'base_url' => $urlRule,
            'chat_base_url' => $urlRule,
            'image_base_url' => $urlRule,
            'tts_base_url' => $urlRule,
            'api_key' => 'nullable|string|max:65535',
            'organization_id' => 'nullable|string|max:128',
            'reverse_proxy' => 'nullable|boolean',
            'proxy_password' => 'nullable|string|max:65535',
            'headers' => 'nullable|array',
            'options' => 'nullable|array',
            'status' => 'nullable|in:active,disabled,error',
            'chat_models' => $modelListRule,
            'chat_models.*' => $modelItemRule,
            'image_models' => $modelListRule,
            'image_models.*' => $modelItemRule,
            'tts_models' => $modelListRule,
            'tts_models.*' => $modelItemRule,
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(
            fn ($rule) => is_array($rule) ? array_merge(['sometimes'], $rule) : 'sometimes|'.$rule,
        )->all();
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
        $this->pendingCatalog = [];

        foreach (ApiConnection::MODEL_TYPES as $type) {
            $field = $type.'_models';
            if (array_key_exists($field, $data)) {
                $this->pendingCatalog[$type] = is_array($data[$field]) ? $data[$field] : [];
                unset($data[$field]);
            }
        }

        if (array_key_exists('api_key', $data)) {
            $secret = trim((string) $data['api_key']);
            if ($secret !== '') {
                $data['api_key_encrypted'] = $secret;
            }
            unset($data['api_key']);
        }
        if (array_key_exists('proxy_password', $data)) {
            $secret = trim((string) $data['proxy_password']);
            if ($secret !== '') {
                $data['proxy_password_encrypted'] = $secret;
            }
            unset($data['proxy_password']);
        }

        if ($action === 'store' && ($data['driver'] ?? null) === ApiProvider::DRIVER_OPENCODE) {
            if (blank($data['base_url'] ?? null) && blank($data['chat_base_url'] ?? null)) {
                $data['chat_base_url'] = ApiProvider::OPENCODE_DEFAULT_BASE_URL;
            }
        }

        if ($action === 'store' && $this->user()) {
            $data['created_by'] = $this->user()->id;
        }

        return $data;
    }

    protected function afterWrite(string $action, $model): void
    {
        foreach ($this->pendingCatalog as $type => $items) {
            $this->replaceCatalog($model, $type, $items);
        }
        $model->unsetRelation('catalog');

        event(new ResourceChanged(
            resource: 'api_providers',
            action: $action,
            payload: [
                'id' => $model->id,
                'name' => $model->name,
                'driver' => $model->driver,
            ],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
        $this->audit('api_provider.'.$action, 'api_provider', $model->id, [
            'name' => $model->name,
            'driver' => $model->driver,
            'models' => $this->pendingCatalog ? array_map('count', $this->pendingCatalog) : null,
        ]);
    }

    /**
     * GET /admin/api-providers/{provider}/models?model_type=chat|image|tts
     * 必须指定类型，只返回该服务商属于该类型的模型。
     */
    public function models(Request $request, int $id): JsonResponse
    {
        $this->authorizeRead();
        $data = $request->validate([
            'model_type' => ['required', 'string', Rule::in(ApiConnection::MODEL_TYPES)],
            'available_only' => 'nullable|boolean',
        ]);

        $provider = $this->query()->findOrFail($id);
        $query = $provider->catalog()->where('model_type', $data['model_type']);
        if ($request->boolean('available_only')) {
            $query->where('is_available', true);
        }
        $models = $query->orderBy('sort_order')->orderBy('id')->get();

        return $this->success(ApiProviderModelResource::collection($models));
    }

    /**
     * PUT /admin/api-providers/{provider}/models/{model_type}
     * 用 models 数组整体替换某一类型的目录；允许字符串或对象条目。
     */
    public function syncModels(Request $request, int $id, string $modelType): JsonResponse
    {
        $this->authorizeWrite();
        if (! in_array($modelType, ApiConnection::MODEL_TYPES, true)) {
            throw ValidationException::withMessages(['model_type' => ['模型类型仅支持 chat / image / tts']]);
        }
        $data = $request->validate(['models' => 'required|array|max:200']);
        $provider = $this->query()->findOrFail($id);
        $this->replaceCatalog($provider, $modelType, $data['models']);
        $provider->unsetRelation('catalog');
        $models = $provider->catalog()->where('model_type', $modelType)->orderBy('sort_order')->orderBy('id')->get();

        $this->audit('api_provider.models.sync', 'api_provider', $provider->id, [
            'model_type' => $modelType,
            'count' => $models->count(),
        ]);

        return $this->success(ApiProviderModelResource::collection($models), '模型目录已更新');
    }

    /** 测试服务商凭据与连通性；测试结果记录在服务商账户上，不影响各模型售价。 */
    public function test(int $id): JsonResponse
    {
        $this->requireAdmin();
        $provider = $this->query()->findOrFail($id);
        $firstModel = $provider->catalog()->where('is_available', true)->orderBy('sort_order')->orderBy('id')->first();
        $type = $firstModel?->model_type ?: ApiConnection::TYPE_CHAT;
        $base = (string) $provider->baseUrlFor($type);

        if ($base === '') {
            return $this->fail('未配置 API 地址', 422);
        }

        try {
            $token = trim((string) $provider->api_key_encrypted);
            if ($token === '' && $provider->driver === ApiProvider::DRIVER_MINIMAX
                && in_array($type, [ApiConnection::TYPE_IMAGE, ApiConnection::TYPE_TTS], true)) {
                $token = trim((string) config('services.minimax.api_key', ''));
            }
            if ($token === '') {
                return $this->fail('未配置 API Key', 422);
            }

            $request = Http::withToken($token)->timeout(15);
            if ($provider->driver === ApiProvider::DRIVER_MINIMAX && ($ca = MiniMaxMediaService::caBundle())) {
                $request = $request->withOptions(['verify' => $ca]);
            }

            if ($provider->driver === ApiProvider::DRIVER_RBQ) {
                // RBQ 的 /v1/models 是只读目录接口，不消耗算力点。
                $base = (string) ($provider->baseUrlFor(ApiConnection::TYPE_CHAT) ?: $base);
                $response = $request->acceptJson()->get(rtrim($base, '/').'/models');
            } elseif ($type === ApiConnection::TYPE_CHAT) {
                $response = $request->acceptJson()->post(rtrim($base, '/').'/chat/completions', [
                    'model' => $firstModel?->model_id ?: 'gpt-4o-mini',
                    'messages' => [['role' => 'user', 'content' => 'ping']],
                    'max_tokens' => 1,
                ]);
            } else {
                // MiniMax 多模态接口根地址不带 /v1；用模型列表做低成本连通性检查。
                $mediaBase = rtrim((string) preg_replace('#/v1$#i', '', $base), '/');
                $response = $request->acceptJson()->get($mediaBase.'/v1/models');
            }

            $ok = $response->successful();
            $provider->forceFill([
                'last_tested_at' => now(),
                'status' => $ok ? 'active' : 'error',
                'test_error' => $ok ? null : substr($response->body(), 0, 500),
            ])->save();

            return $this->success(
                ['ok' => $ok, 'status' => $response->status(), 'provider_id' => $provider->id],
                $ok ? '连接正常' : '连接失败',
                $ok ? 200 : 422,
            );
        } catch (\Throwable $e) {
            $provider->forceFill([
                'last_tested_at' => now(),
                'status' => 'error',
                'test_error' => substr($e->getMessage(), 0, 500),
            ])->save();

            return $this->fail('连接异常: '.$e->getMessage(), 422);
        }
    }

    /**
     * @param  array<int, mixed>  $items
     */
    protected function replaceCatalog(ApiProvider $provider, string $type, array $items): void
    {
        $existing = $provider->catalog()->where('model_type', $type)->get()->keyBy('model_id');
        $kept = [];
        $order = 0;

        foreach ($items as $item) {
            $previous = null;
            if (is_string($item)) {
                $modelId = trim($item);
                $label = null;
                $metadata = null;
                $available = true;
                $preserve = true;
            } elseif (is_array($item)) {
                $rawId = $item['model_id'] ?? $item['id'] ?? null;
                $modelId = is_scalar($rawId) ? trim((string) $rawId) : '';
                $label = array_key_exists('label', $item) ? trim((string) $item['label']) : null;
                $metadata = array_key_exists('metadata', $item) ? $item['metadata'] : null;
                $available = array_key_exists('is_available', $item) ? (bool) $item['is_available'] : true;
                $preserve = ! array_key_exists('label', $item) && ! array_key_exists('metadata', $item);
            } else {
                throw ValidationException::withMessages(['models' => ['模型条目必须是模型 ID 字符串，或含 model_id 的对象']]);
            }

            if ($modelId === '' || strlen($modelId) > 128) {
                throw ValidationException::withMessages(['models' => ['模型 ID 不能为空，且不能超过 128 个字符']]);
            }
            if (in_array($modelId, $kept, true)) {
                continue;
            }

            $kept[] = $modelId;
            $previous = $existing->get($modelId);
            if ($previous) {
                if ($preserve) {
                    $label = $previous->label;
                    $metadata = $previous->metadata;
                    $available = $previous->is_available;
                }
                $previous->fill([
                    'label' => $label !== '' ? $label : $previous->label,
                    'metadata' => $metadata,
                    'is_available' => $available,
                    'sort_order' => $order,
                ])->save();
            } else {
                ApiProviderModel::create([
                    'api_provider_id' => $provider->id,
                    'model_type' => $type,
                    'model_id' => $modelId,
                    'label' => $label !== '' ? $label : null,
                    'metadata' => $metadata,
                    'is_available' => $available,
                    'sort_order' => $order,
                ]);
            }
            $order++;
        }

        foreach ($existing as $modelId => $row) {
            if (! in_array($modelId, $kept, true)) {
                $row->delete();
            }
        }
    }
}
