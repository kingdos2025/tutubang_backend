<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

abstract class CrudController extends ApiController
{
    protected string $model;

    protected string $resource;

    protected ?string $storeRequest = null;

    protected ?string $updateRequest = null;

    protected array $storeRules = [];

    protected array $updateRules = [];

    protected array $with = [];

    protected array $filters = [];

    protected array $searchable = [];

    /** 关联表字段参与关键字搜索（如 tags.name） */
    protected array $searchableRelations = [];

    /** JSON / 文本列额外参与 LIKE 搜索（如 tags_raw） */
    protected array $searchableJson = [];

    /** 追加允许排序的字段白名单 */
    protected array $sortable = [];

    protected string $orderBy = 'id';

    protected bool $userOwned = false;

    protected string $userColumn = 'user_id';

    protected ?string $creatorColumn = null;

    protected function authorizeRead(): void
    {
        // 默认登录用户可读，子类可覆盖。
    }

    protected function authorizeWrite(): void
    {
        // 默认登录用户可写，子类可覆盖为管理员/创作者校验。
    }

    protected function validated(string $action): array
    {
        $requestClass = $action === 'store' ? $this->storeRequest : $this->updateRequest;

        if ($requestClass) {
            return app($requestClass)->validated();
        }

        return request()->validate($action === 'store' ? $this->storeRules : $this->updateRules);
    }

    protected function afterWrite(string $action, $model): void
    {
        // 子类可覆盖以广播事件或写审计日志。
    }

    protected function query(): Builder
    {
        $query = $this->scopedQuery($this->model, $this->userOwned, $this->userColumn);

        if ($this->with) {
            $query->with($this->with);
        }

        // 过滤 / 搜索 / 排序只用于列表；show/update/destroy 的请求体里也可能出现
        // 同名字段（如 enabled、status），若参与查询会导致 findOrFail 误判 404。
        if (request()->route()?->getActionMethod() === 'index') {
            foreach ($this->filters as $field) {
                if (request()->filled($field)) {
                    $query->where($field, request()->input($field));
                }
            }

            if (request()->filled('search') && ($this->searchable || $this->searchableRelations || $this->searchableJson)) {
                $keyword = '%'.request()->string('search')->toString().'%';
                $query->where(function (Builder $q) use ($keyword): void {
                    foreach ($this->searchable as $field) {
                        $q->orWhere($field, 'like', $keyword);
                    }
                    foreach ($this->searchableJson as $field) {
                        $q->orWhere($field, 'like', $keyword);
                    }
                    foreach ($this->searchableRelations as $relation) {
                        $q->orWhereHas($relation, fn (Builder $related) => $related->where('name', 'like', $keyword));
                    }
                });
            }

            $sort = request()->string('sort', $this->orderBy)->toString();
            $direction = request()->string('direction', 'desc')->toString() === 'asc' ? 'asc' : 'desc';
            $sortable = array_merge([$this->orderBy], $this->filters, $this->searchable, $this->sortable);
            if (in_array($sort, $sortable, true)) {
                $query->orderBy($sort, $direction);
                // 同值排序时用 id 作稳定的次序，保证分页加载不重复 / 不漏项
                if ($sort !== $this->orderBy) {
                    $query->orderBy((new $this->model)->getTable().'.id', $direction);
                }
            }
        }

        return $query;
    }

    public function index(): JsonResponse
    {
        $this->authorizeRead();
        $perPage = min(max(request()->integer('per_page', 50), 1), 100);

        return $this->success($this->resource::collection($this->query()->paginate($perPage)));
    }

    public function show(int $id): JsonResponse
    {
        $this->authorizeRead();
        $model = $this->query()->findOrFail($id);

        return $this->success(new $this->resource($model));
    }

    public function store(): JsonResponse
    {
        $this->authorizeWrite();
        $data = $this->validated('store');
        // 非超管创建带 tenant_id 的资源时，归属当前租户，避免写入平台全局。
        $user = $this->user();
        if ($user && ! $user->isSuperAdmin() && $user->tenant_id
            && \Illuminate\Support\Facades\Schema::hasColumn((new $this->model)->getTable(), 'tenant_id')) {
            $data['tenant_id'] = $user->tenant_id;
        }
        if ($this->userOwned && $this->user()) {
            $data[$this->userColumn] = $this->user()->id;
        }
        if ($this->creatorColumn && $this->user()) {
            $data[$this->creatorColumn] = $this->user()->id;
        }
        $model = $this->model::create($data);
        $this->afterWrite('create', $model);

        return $this->success(new $this->resource($model->fresh()), '创建成功', 201);
    }

    public function update(int $id): JsonResponse
    {
        $this->authorizeWrite();
        $model = $this->query()->findOrFail($id);
        $data = $this->validated('update');
        $model->update($data);
        $this->afterWrite('update', $model);

        return $this->success(new $this->resource($model->fresh()), '更新成功');
    }

    public function destroy(int $id): JsonResponse
    {
        $this->authorizeWrite();
        $model = $this->query()->findOrFail($id);
        $model->delete();
        $this->afterWrite('delete', $model);

        return $this->success(null, '删除成功');
    }
}
