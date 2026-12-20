<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\Task;

class AdminTaskController extends AdminCrudController
{
    protected string $model = Task::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'tasks';

    protected array $filters = ['period', 'trigger_type', 'is_active'];

    protected array $searchable = ['title', 'code'];

    public function __construct()
    {
        $rules = [
            'code' => 'required|string|max:64',
            'group_name' => 'nullable|string|max:64',
            'title' => 'required|string|max:191',
            'description' => 'nullable|string',
            'period' => 'nullable|in:daily,weekly,once,milestone',
            'trigger_type' => 'nullable|in:sign_in,chat_count,publish_card,like_card,invite,heat,telegram,manual',
            'trigger_config' => 'nullable|array',
            'target_value' => 'nullable|integer|min:1',
            'reward_asset' => 'nullable|in:coins',
            'reward_amount' => ['nullable', 'integer', 'min:0', 'regex:/^(0|[1-9][0-9]*00)$/'],
            'vip_only' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(
            fn ($rule) => is_array($rule) ? array_merge(['sometimes'], $rule) : 'sometimes|'.$rule,
        )->all();
    }
}
