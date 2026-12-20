<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\AdminCrudController;
use App\Http\Resources\Api\V1\GenericResource;
use App\Models\AiModelPrice;
use Illuminate\Validation\ValidationException;

/**
 * 模型计费价格：后台直接填写用户最终收费单价（USD），不再二次乘倍率。
 */
class AiModelPriceController extends AdminCrudController
{
    protected string $model = AiModelPrice::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'ai_model_prices';

    protected array $filters = ['model_type', 'is_active'];

    protected array $searchable = ['model', 'provider', 'notes'];

    public function __construct()
    {
        $rules = [
            'model_type' => 'required|in:chat,image,tts',
            'model' => 'required|string|max:128',
            'provider' => 'nullable|string|max:64',
            'input_price' => 'nullable|numeric|min:0|max:1000000',
            'output_price' => 'nullable|numeric|min:0|max:1000000',
            'cache_read_price' => 'nullable|numeric|min:0|max:1000000',
            'cache_write_price' => 'nullable|numeric|min:0|max:1000000',
            'unit_price' => 'nullable|numeric|min:0|max:1000000',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:512',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $rule): string => 'sometimes|'.$rule)->all();
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);
        $id = $action === 'update' ? (int) request()->route('model_price') : null;
        $existing = $id ? AiModelPrice::find($id) : null;
        if ($action === 'store') {
            $data['is_active'] = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $data['model_type'] = $data['model_type'] ?? 'chat';
        }
        $type = $data['model_type'] ?? $existing?->model_type ?? 'chat';
        $modelName = trim((string) ($data['model'] ?? $existing?->model ?? ''));
        if ($modelName !== '') {
            $data['model'] = $modelName;
            $duplicate = AiModelPrice::query()
                ->where('model_type', $type)
                ->where('model', $modelName)
                ->when($id, fn ($q) => $q->whereKeyNot($id))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['model' => ['该计费类型下已存在同名模型的价格配置']]);
            }
        }

        $pick = fn (string $key) => array_key_exists($key, $data) ? $data[$key] : ($existing ? $existing->{$key} : null);
        $effectiveActive = $action === 'store' ? (bool) ($data['is_active'] ?? true) : (bool) $pick('is_active');
        if ($effectiveActive) {
            if ($type === 'chat') {
                $input = $pick('input_price');
                $output = $pick('output_price');
                if (! is_numeric($input) || (float) $input <= 0) {
                    throw ValidationException::withMessages(['input_price' => ['启用的对话计费必须填写大于 0 的输入收费价（USD / 1M tokens）']]);
                }
                if (! is_numeric($output) || (float) $output <= 0) {
                    throw ValidationException::withMessages(['output_price' => ['启用的对话计费必须填写大于 0 的输出收费价（USD / 1M tokens）']]);
                }
            } else {
                $unitPrice = $pick('unit_price');
                if (! is_numeric($unitPrice) || (float) $unitPrice <= 0) {
                    $label = $type === 'image' ? '每张图片收费价' : '每千字符收费价';
                    throw ValidationException::withMessages(['unit_price' => ["启用的{$label}必须大于 0"]]);
                }
            }
        }

        return $data;
    }
}
