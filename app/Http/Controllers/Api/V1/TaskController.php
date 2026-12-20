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
use RuntimeException;

class TaskController extends ApiController
{
    public function index(TaskProgressService $tasks): JsonResponse
    {
        $user = $this->user();
        $rows = Task::query()
            ->where('is_active', true)
            ->where(function ($q) use ($user) {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id);
            })
            ->with(['userTasks' => fn ($q) => $q->where('user_id', $user->id)])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(function (Task $task) use ($user, $tasks) {
                if ($task->vip_only && ! $user->vip_until?->isFuture()) {
                    return false;
                }
                $key = $tasks->periodKey($task);
                $progress = $task->userTasks->firstWhere('period_key', $key);
                if (! $progress) {
                    UserTask::firstOrCreate(
                        ['user_id' => $user->id, 'task_id' => $task->id, 'period_key' => $key],
                        ['progress' => 0, 'target_value' => $task->target_value, 'status' => 'progress'],
                    );
                    $task->load(['userTasks' => fn ($q) => $q->where('user_id', $user->id)]);
                }

                return true;
            })
            ->values();

        return $this->success(TaskResource::collection($rows));
    }

    public function claim(int $id, WalletService $wallet, TaskProgressService $tasks): JsonResponse
    {
        $user = $this->user();
        $task = Task::query()
            ->where('is_active', true)
            ->where(function ($q) use ($user): void {
                $q->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id);
            })
            ->findOrFail($id);
        if ($task->vip_only && ! $user->vip_until?->isFuture()) {
            return $this->fail('该任务仅限有效会员领取', 422);
        }
        $key = $tasks->periodKey($task);
        $progress = UserTask::where('user_id', $user->id)
            ->where('task_id', $task->id)
            ->where('period_key', $key)
            ->first();
        if (! $progress) {
            return $this->fail('任务尚未开始，请刷新任务列表后重试', 422);
        }
        if ($progress->status === 'claimed') {
            return $this->fail('奖励已领取', 409);
        }

        if ($task->reward_asset !== 'coins') {
            return $this->fail('当前任务奖励仅支持金币，钻石只能通过充值获得', 422);
        }
        $rewardAmount = (int) $task->reward_amount;
        if ($rewardAmount <= 0 || $rewardAmount % 100 !== 0) {
            return $this->fail('任务奖励金币必须为 100 的正整数倍', 422);
        }

        try {
            DB::transaction(function () use ($progress, $wallet, $user, $task): void {
                // 行锁 + 二次状态断言：并发两次领取时只有第一个事务能把 claim 改成 claimed。
                $locked = UserTask::whereKey($progress->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'claimed') {
                    throw new RuntimeException('奖励已领取');
                }
                if ($locked->status !== 'claim') {
                    throw new RuntimeException('任务尚未完成');
                }
                $locked->update(['status' => 'claimed', 'claimed_at' => now()]);
                $wallet->credit(
                    $user,
                    'coins',
                    (int) $task->reward_amount,
                    'reward',
                    'task_claim',
                    $locked->id,
                    $task->title,
                    'task_claim:'.$locked->id,
                );
            });
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), str_contains($e->getMessage(), '已领取') ? 409 : 422);
        }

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

    public function progress(int $id, TaskProgressService $tasks): JsonResponse
    {
        $user = $this->user();
        $task = Task::query()->findOrFail($id);
        $progress = UserTask::where('user_id', $user->id)
            ->where('task_id', $task->id)
            ->where('period_key', $tasks->periodKey($task))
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
