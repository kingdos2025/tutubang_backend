<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AdminAuditLog;
use Illuminate\Http\JsonResponse;

/**
 * SillyTavernTool 管理台使用的只读审计日志接口。
 */
class AdminAuditLogController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->requireAdmin();

        $query = AdminAuditLog::query()->with('user:id,name,email,role');
        $user = $this->user();

        if (! $user->isSuperAdmin()) {
            $tenantId = $user->tenant_id;
            $query->where(function ($q) use ($tenantId): void {
                $q->whereNull('tenant_id');
                if ($tenantId) {
                    $q->orWhere('tenant_id', $tenantId);
                }
            });
        }

        if (request()->filled('action')) {
            $query->where('action', request()->string('action')->toString());
        }

        if (request()->filled('search')) {
            $keyword = '%'.request()->string('search')->toString().'%';
            $query->where(function ($q) use ($keyword): void {
                $q->where('action', 'like', $keyword)
                    ->orWhere('target_type', 'like', $keyword)
                    ->orWhere('ip', 'like', $keyword);
            });
        }

        $perPage = min(max(request()->integer('per_page', 50), 1), 100);
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        $logs = collect($paginator->items())->map(function (AdminAuditLog $log): array {
            return [
                'id' => $log->id,
                'tenant_id' => $log->tenant_id,
                'action' => $log->action,
                'target_type' => $log->target_type,
                'target_id' => $log->target_id,
                'payload' => $log->after ?? $log->before,
                'ip' => $log->ip,
                'user_agent' => $log->user_agent,
                'admin' => $log->user ? [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                    'email' => $log->user->email,
                    'role' => $log->user->role,
                ] : null,
                'created_at' => optional($log->created_at)->toISOString(),
            ];
        });

        return $this->success($logs, 'ok', 200, $this->paginationMeta($paginator));
    }
}
