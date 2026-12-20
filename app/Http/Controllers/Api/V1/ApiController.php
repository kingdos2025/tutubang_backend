<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\Schema;

abstract class ApiController extends Controller
{
    protected function success(mixed $data = null, string $message = 'ok', int $status = 200, ?array $meta = null): JsonResponse
    {
        // 分页资源统一在外层带 meta（保留 data 为数组，兼容现有前端 itemsOf）
        if ($data instanceof ResourceCollection && $data->resource instanceof LengthAwarePaginator) {
            $paginator = $data->resource;
            $data = $data->resolve(request());
            $meta = $meta ?? $this->paginationMeta($paginator);
        }

        $payload = [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];
        if ($meta !== null) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $status);
    }

    /**
     * @return array{current_page:int,last_page:int,per_page:int,total:int,from:?int,to:?int}
     */
    protected function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    protected function fail(string $message = '请求失败', int $status = 400, array $errors = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $status);
    }

    protected function user(): ?User
    {
        return auth('sanctum')->user();
    }

    protected function tenantId(): ?int
    {
        $user = $this->user();

        return $user?->tenant_id ? (int) $user->tenant_id : null;
    }

    /**
     * 统一的多租户 + 用户归属查询约束。
     */
    protected function scopedQuery(string $modelClass, bool $userOwned = false, string $userColumn = 'user_id'): Builder
    {
        $query = $modelClass::query();
        $instance = new $modelClass;
        $hasTenant = Schema::hasColumn($instance->getTable(), 'tenant_id');
        $user = $this->user();

        if ($hasTenant) {
            if ($user?->isSuperAdmin()) {
                if (request()->filled('tenant_id')) {
                    $query->where('tenant_id', request()->integer('tenant_id'));
                }
            } else {
                $query->where(function (Builder $q) use ($user): void {
                    $q->whereNull('tenant_id');
                    if ($user?->tenant_id) {
                        $q->orWhere('tenant_id', $user->tenant_id);
                    }
                });
            }
        }

        if ($userOwned && $user && ! $user->isAdmin()) {
            $query->where($userColumn, $user->id);
        }

        return $query;
    }

    protected function requireAdmin(): User
    {
        $user = $this->user();
        if (! $user || ! $user->isAdmin()) {
            abort(403, '需要管理员权限');
        }

        return $user;
    }

    protected function audit(string $action, ?string $targetType = null, ?int $targetId = null, array $payload = []): void
    {
        $user = $this->user();
        AdminAuditLog::create([
            'tenant_id' => $user?->tenant_id,
            'user_id' => $user?->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'after' => $payload ?: null,
            'ip' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 500),
        ]);
    }
}
