<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\PromptTemplate;

class PromptTemplateController extends AdminCrudController
{
    protected string $model = PromptTemplate::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'prompt_templates';

    protected array $filters = ['type', 'is_active'];

    protected array $searchable = ['name'];

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'type' => 'nullable|in:system,user,impersonation,continue,new_chat,other',
            'content' => 'required|string',
            'variables' => 'nullable|array',
            'sort_order' => 'nullable|integer',
            'is_active' => 'nullable|boolean',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }
}
