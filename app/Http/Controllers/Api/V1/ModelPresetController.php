<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\ModelPreset;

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
            'api_connection_id' => 'nullable|integer|exists:api_connections,id',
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
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);
        if ($this->user()) {
            $data['created_by'] = $this->user()->id;
        }

        return $data;
    }
}
