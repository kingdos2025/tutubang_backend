<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use App\Models\UserTask;

/**
 * 用户任务进度推进器。
 *
 * 真实动作驱动：发消息（chat_count）、收藏角色（like_card）、签到（sign_in）。
 * 进度达到 target_value 后状态置为 claim（可领取），领取走 TaskController::claim。
 */
class TaskProgressService
{
    public function periodKey(Task $task): string
    {
        // 业务日历按北京时间自然日 / 周计算，避免服务器 UTC 时区导致每日任务提前 8 小时重置或旧进度误判。
        $now = now('Asia/Shanghai');

        return match ($task->period) {
            'daily' => $now->format('Y-m-d'),
            'weekly' => $now->copy()->startOfWeek()->format('Y-W'),
            default => 'once',
        };
    }

    /**
     * 按触发类型累加进度，返回被推进的任务数。
     */
    public function bump(User $user, string $triggerType, int $amount = 1): int
    {
        if ($amount <= 0) {
            return 0;
        }

        $tasks = Task::query()
            ->where('is_active', true)
            ->where('trigger_type', $triggerType)
            ->where(function ($q) use ($user): void {
                $q->whereNull('tenant_id');
                if ($user->tenant_id) {
                    $q->orWhere('tenant_id', $user->tenant_id);
                }
            })
            ->get();

        $touched = 0;
        foreach ($tasks as $task) {
            if ($task->vip_only && ! $user->vip_until?->isFuture()) {
                continue;
            }

            $row = UserTask::firstOrCreate(
                [
                    'user_id' => $user->id,
                    'task_id' => $task->id,
                    'period_key' => $this->periodKey($task),
                ],
                [
                    'progress' => 0,
                    'target_value' => $task->target_value,
                    'status' => 'progress',
                ],
            );

            if (in_array($row->status, ['claim', 'claimed'], true)) {
                continue;
            }

            $row->progress = min((int) $task->target_value, (int) $row->progress + $amount);
            $row->target_value = (int) $task->target_value;
            if ($row->progress >= (int) $task->target_value) {
                $row->status = 'claim';
            }
            $row->save();
            $touched++;
        }

        return $touched;
    }
}
