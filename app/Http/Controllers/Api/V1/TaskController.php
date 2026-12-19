<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\NotificationCreated;
use App\Events\TaskCompleted;
use App\Http\Resources\Api\V1\GenericResource;
use App\Http\Resources\Api\V1\TaskResource;
use App\Models\Notification;
use App\Models\Task;
use App\Models\UserTask;
use App\Services\WalletService;
use App\Services\TaskProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class TaskController extends ApiController
{
    protected function periodKey(Task $task): string
    {
        return match ($task->period) {
            'daily' => now()->format('Y-m-d'),
            'weekly' => now()->startOfWeek()->format('Y-W'),
            default => 'once',
        };
    }

    public function index(): JsonResponse
    {
        $user = $this->user();
        $tasks = Task::query()
            ->where('is_active', true)
            ->where(function ($q) use ($user) {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id);
            })
            ->with(['userTasks' => fn ($q) => $q->where('user_id', $user->id)])
            ->orderBy('sort_order')
            ->get()
            ->filter(function (Task $task) use ($user) {
                if ($task->vip_only && ! $user->vip_until?->isFuture()) {
                    return false;
                }
                $key = $this->periodKey($task);
                $progress = $task->userTasks->firstWhere('period_key', $key);

                if (! $progress) {
                    UserTask::create([
                        'user_id' => $user->id,
                        'task_id' => $task->id,
                        'period_key' => $key,
                        'target_value' => $task->target_value,
                    ]);
                    $task->load(['userTasks' => fn ($q) => $q->where('user_id', $user->id)]);
                } elseif ($task->period === 'daily' && $progress->created_at?->isBefore(now()->startOfDay())) {
                    $progress->update(['progress' => 0, 'status' => 'progress', 'claimed_at' => null]);
                }

                return true;
            })
            ->values();

        return $this->success(TaskResource::collection($tasks));
    }

    public function claim(int $id, WalletService $wallet): JsonResponse
    {
        $user = $this->user();
        $task = Task::query()->findOrFail($id);
        $key = $this->periodKey($task);
        $progress = UserTask::where('user_id', $user->id)
            ->where('task_id', $task->id)
            ->where('period_key', $key)
            ->firstOrFail();

        if ($progress->status === 'claimed') {
            return $this->fail('奖励已领取', 409);
        }
        if ($progress->status !== 'claim') {
            return $this->fail('任务尚未完成', 422);
        }

        // 领取状态与钱包入账必须同一事务：任何一步失败都回滚，避免「已领取但没到账」
        DB::transaction(function () use ($progress, $wallet, $user, $task): void {
            $progress->update(['status' => 'claimed', 'claimed_at' => now()]);
            $wallet->credit($user, $task->reward_asset, (int) $task->reward_amount, 'reward', 'task', $task->id, $task->title);
        });

        $notification = Notification::create([
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
            'type' => 'task_reward',
            'title' => '任务奖励到账',
            'content' => $task->title.' +'.$task->reward_amount.' '.$task->reward_asset,
        ]);

        event(new TaskCompleted(
            userId: $user->id,
            taskId: $task->id,
            title: $task->title,
            asset: $task->reward_asset,
            amount: (int) $task->reward_amount,
            tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
        ));
        event(new NotificationCreated($user->id, $notification->id, $notification->type, $notification->title, $user->tenant_id ? (int) $user->tenant_id : null));

        return $this->success([
            'task_id' => $task->id,
            'reward_asset' => $task->reward_asset,
            'reward_amount' => $task->reward_amount,
        ], '领取成功');
    }

    public function progress(int $id): JsonResponse
    {
        $user = $this->user();
        $task = Task::query()->findOrFail($id);
        $progress = UserTask::where('user_id', $user->id)
            ->where('task_id', $task->id)
            ->where('period_key', $this->periodKey($task))
            ->first();

        return $this->success($progress ? new GenericResource($progress) : null);
    }

    /**
     * 每日签到：把 sign_in 类任务的当日进度推到目标（status → claim），随后可领取奖励。
     */
    public function signIn(TaskProgressService $tasks): JsonResponse
    {
        $touched = $tasks->bump($this->user(), 'sign_in', 1);

        if ($touched === 0) {
            return $this->success(['tasks' => 0], '今日已签到');
        }

        return $this->success(['tasks' => $touched], '签到成功，可领取奖励');
    }
}
