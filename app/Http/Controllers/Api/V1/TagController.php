<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\Tag;

class TagController extends AdminCrudController
{
    protected string $model = Tag::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'tags';

    protected array $filters = ['type'];

    protected array $searchable = ['name', 'slug'];

    public function __construct()
    {
        $rules = [
            'name' => 'required|string|max:191',
            'slug' => 'nullable|string|max:191',
            'color' => 'nullable|string|max:32',
            'type' => 'nullable|in:character,world,general',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }
}
