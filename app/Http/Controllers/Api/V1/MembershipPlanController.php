<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\MembershipPlanResource;
use App\Models\MembershipPlan;

class MembershipPlanController extends CrudController
{
    protected string $model = MembershipPlan::class;

    protected string $resource = MembershipPlanResource::class;

    protected array $filters = ['status'];

    protected array $searchable = ['name', 'code'];

    public function __construct()
    {
        $rules = [
            'code' => 'required|string|max:64',
            'name' => 'required|string|max:191',
            'duration_days' => 'required|integer|min:1',
            'price' => 'required|numeric|min:0',
            'currency' => 'nullable|string|size:3',
            'bonus_diamonds' => ['nullable', 'integer', 'min:0', 'regex:/^(0|[1-9][0-9]*00)$/'],
            'total_diamonds' => ['nullable', 'integer', 'min:0', 'regex:/^(0|[1-9][0-9]*00)$/'],
            'daily_coins' => ['nullable', 'integer', 'min:0', 'regex:/^(0|[1-9][0-9]*00)$/'],
            'bonus_percent' => 'nullable|integer|min:0',
            'hot' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
            'features' => 'nullable|array',
            'status' => 'nullable|in:active,inactive',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(
            fn ($rule) => is_array($rule) ? array_merge(['sometimes'], $rule) : 'sometimes|'.$rule,
        )->all();
    }

    protected function authorizeRead(): void
    {
        // 套餐列表对登录用户公开。
    }

    protected function authorizeWrite(): void
    {
        $this->requireAdmin();
    }

    protected function afterWrite(string $action, $model): void
    {
        event(new ResourceChanged(
            resource: 'membership_plans',
            action: $action,
            payload: ['id' => $model->id, 'code' => $model->code],
            tenantId: $model->tenant_id ? (int) $model->tenant_id : null,
        ));
        $this->audit('membership_plan.'.$action, 'membership_plan', $model->id);
    }
}
