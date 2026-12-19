<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\ApiConnection;
use App\Models\ModelPreset;
use Illuminate\Validation\Rule;

class ModelPresetController extends AdminCrudController
{
    protected string $model = ModelPreset::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'model_presets';

    protected array $filters = ['api_connection_id', 'is_default', 'is_public'];

    protected array $searchable = ['name', 'description'];

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'description' => 'nullable|string|max:512',
            'api_connection_id' => [
                'nullable',
                'integer',
                Rule::exists('api_connections', 'id')->where(
                    fn ($query) => $query
                        ->where('model_type', ApiConnection::TYPE_CHAT)
                        ->whereNull('deleted_at'),
                ),
            ],
            'parameters' => 'nullable|array',
            'prompts' => 'nullable|array',
            'prompt_order' => 'nullable|array',
            'system_prompt' => 'nullable|string',
            'post_history_instructions' => 'nullable|string',
            'impersonation_prompt' => 'nullable|string',
            'continue_postfix' => 'nullable|string|max:512',
            'is_default' => 'nullable|boolean',
            'is_public' => 'nullable|boolean',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(
            fn ($rule) => is_array($rule) ? array_merge(['sometimes'], $rule) : 'sometimes|'.$rule,
        )->all();
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);
        if ($this->user() && $action === 'store') {
            $data['created_by'] = $this->user()->id;
        }

        return $data;
    }

    /**
     * 同一租户内只允许一个默认预设：把某个预设设为默认时，自动取消其余预设的默认标记。
     * 仍需保留 parent::afterWrite 的事件广播与审计日志。
     */
    protected function afterWrite(string $action, $model): void
    {
        if ($model->is_default) {
            $query = ModelPreset::query()
                ->where('id', '!=', $model->id)
                ->where('is_default', true);

            if ($model->tenant_id === null) {
                $query->whereNull('tenant_id');
            } else {
                $query->where('tenant_id', $model->tenant_id);
            }

            $query->update(['is_default' => false]);
        }

        parent::afterWrite($action, $model);
    }
}
