<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\ApiConnectionResource;
use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ApiProviderModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * 已添加到平台的模型条目（按 chat / image / tts 分型，并维护售价与启停）。
 *
 * 服务商资料、API Key 与上游模型目录由 ApiProviderController 管理；
 * 这里创建条目时必须从指定服务商的同类型模型目录中选择。
 */
class ApiConnectionController extends CrudController
{
    protected string $model = ApiConnection::class;

    protected string $resource = ApiConnectionResource::class;

    protected array $with = ['apiProvider'];

    protected array $filters = ['status', 'model_type', 'api_provider_id'];

    protected array $searchable = ['name', 'default_model'];

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'api_provider_id' => 'required|integer',
            'model_type' => 'required|string|in:chat,image,tts',
            'default_model' => 'required|string|max:128',
            'status' => 'nullable|in:active,disabled,error',
            'priority' => 'nullable|integer|min:0',
            'input_price' => 'nullable|numeric|min:0|max:1000000',
            'output_price' => 'nullable|numeric|min:0|max:1000000',
            'cache_read_price' => 'nullable|numeric|min:0|max:1000000',
            'cache_write_price' => 'nullable|numeric|min:0|max:1000000',
            'unit_price' => 'nullable|numeric|min:0|max:1000000',
            'unit_seconds' => 'nullable|integer|min:1|max:3600',
            'billing_enabled' => 'nullable|boolean',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $rule): string => 'sometimes|'.$rule)->all();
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

        if ($this->user()) {
            $data['created_by'] = $this->user()->id;
        }

        $id = $action === 'update' ? (int) request()->route('api_connection') : null;
        $existing = $id ? $this->query()->find($id) : null;
        $providerId = (int) ($data['api_provider_id'] ?? $existing?->api_provider_id ?? 0);
        $type = (string) ($data['model_type'] ?? $existing?->model_type ?? ApiConnection::TYPE_CHAT);
        $model = trim((string) ($data['default_model'] ?? $existing?->default_model ?? ''));

        $provider = $providerId > 0 ? ApiProvider::query()->find($providerId) : null;
        if (! $provider) {
            throw ValidationException::withMessages(['api_provider_id' => ['请选择存在的服务商']]);
        }
        if ($model === '') {
            throw ValidationException::withMessages(['default_model' => ['请选择要添加的模型']]);
        }

        $sameSelection = $existing
            && (int) $existing->api_provider_id === $providerId
            && $existing->model_type === $type
            && $existing->default_model === $model;

        if (! $sameSelection) {
            $offered = ApiProviderModel::query()
                ->where('api_provider_id', $providerId)
                ->where('model_type', $type)
                ->where('model_id', $model)
                ->where('is_available', true)
                ->exists();
            if (! $offered) {
                throw ValidationException::withMessages([
                    'default_model' => ['所选模型不在该服务商提供的'.self::typeLabel($type).'模型列表中，请从服务商模型列表中选择'],
                ]);
            }

            $duplicate = ApiConnection::query()
                ->where('api_provider_id', $providerId)
                ->where('model_type', $type)
                ->where('default_model', $model)
                ->when($id, fn ($query) => $query->where('id', '!=', $id))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['default_model' => ['该服务商的这个模型已经添加过了']]);
            }
        }

        $status = (string) ($data['status'] ?? $existing?->status ?? 'active');
        $billingEnabled = array_key_exists('billing_enabled', $data)
            ? (bool) $data['billing_enabled']
            : (bool) ($existing?->billing_enabled ?? true);
        $pick = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : $existing?->{$key};

        if ($billingEnabled && $status === 'active') {
            if ($type === ApiConnection::TYPE_CHAT) {
                if (! is_numeric($pick('input_price')) || (float) $pick('input_price') <= 0) {
                    throw ValidationException::withMessages([
                        'input_price' => ['启用计费的对话模型必须填写大于 0 的输入收费价（USD / 百万 tokens）'],
                    ]);
                }
                if (! is_numeric($pick('output_price')) || (float) $pick('output_price') <= 0) {
                    throw ValidationException::withMessages([
                        'output_price' => ['启用计费的对话模型必须填写大于 0 的输出收费价（USD / 百万 tokens）'],
                    ]);
                }
            } elseif ($type === ApiConnection::TYPE_IMAGE) {
                if (! is_numeric($pick('unit_price')) || (float) $pick('unit_price') <= 0) {
                    throw ValidationException::withMessages([
                        'unit_price' => ['启用计费的生图模型必须填写大于 0 的每张收费价（USD / 张）'],
                    ]);
                }
            } else {
                if (! is_numeric($pick('unit_price')) || (float) $pick('unit_price') <= 0) {
                    throw ValidationException::withMessages([
                        'unit_price' => ['启用计费的 TTS 模型必须填写大于 0 的该时长收费价（USD）'],
                    ]);
                }
                if (! is_numeric($pick('unit_seconds')) || (int) $pick('unit_seconds') < 1) {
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
                'api_provider_id' => $model->api_provider_id,
                'provider' => $model->provider,
                'model_type' => $model->model_type,
                'default_model' => $model->default_model,
            ],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
        $this->audit('api_connection.'.$action, 'api_connection', $model->id, [
            'name' => $model->name,
            'api_provider_id' => $model->api_provider_id,
            'model_type' => $model->model_type,
            'default_model' => $model->default_model,
        ]);
    }

    /** 兼容旧入口：测试实际使用的是模型所属服务商的凭据与接口。 */
    public function test(int $id): JsonResponse
    {
        $this->requireAdmin();
        $connection = $this->query()->findOrFail($id);

        return app(ApiProviderController::class)->test((int) $connection->api_provider_id);
    }

    protected static function typeLabel(string $type): string
    {
        return match ($type) {
            ApiConnection::TYPE_IMAGE => '生图',
            ApiConnection::TYPE_TTS => '语音',
            default => '对话',
        };
    }
}
