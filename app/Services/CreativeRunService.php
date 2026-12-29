<?php

namespace App\Services;

use App\Jobs\GenerateCreativeItem;
use App\Jobs\PlanCreativeRun;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\CreativeEvent;
use App\Models\CreativeItem;
use App\Models\CreativeRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CreativeRunService
{
    public const TYPE_STORYBOARD = 'storyboard';

    public const TYPE_MANGA = 'manga';

    public const TYPE_VOICE = 'voice';

    public const TYPES = [self::TYPE_STORYBOARD, self::TYPE_MANGA, self::TYPE_VOICE];

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PLANNING = 'planning';

    public const STATUS_PLANNED = 'planned';

    public const STATUS_GENERATING = 'generating';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const TERMINAL_STATUSES = [self::STATUS_COMPLETED, self::STATUS_PARTIAL, self::STATUS_FAILED, self::STATUS_CANCELLED];

    public function create(ChatSession $session, ChatMessage $message, string $type, array $params): CreativeRun
    {
        if (! in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessages(['type' => ['不支持的创作类型']]);
        }
        if ((int) $message->session_id !== (int) $session->id || $message->role !== 'assistant') {
            throw ValidationException::withMessages(['message' => ['只能针对当前对话的角色回复创建 AI 创作']]);
        }
        if (trim((string) $message->content) === '') {
            throw ValidationException::withMessages(['message' => ['这条回复没有可创作的内容']]);
        }

        $params['source_hash'] = hash('sha256', (string) $message->content);
        $run = CreativeRun::create([
            'tenant_id' => $session->tenant_id ?: null,
            'user_id' => $session->user_id,
            'chat_session_id' => $session->id,
            'chat_message_id' => $message->id,
            'type' => $type,
            'status' => 'queued',
            'params' => $params,
        ]);

        $this->appendEvent($run, 'run.created', ['type' => $type]);
        PlanCreativeRun::dispatch($run->id);
        app(QueueWorkerLauncher::class)->kick();

        Log::info('creative.run.created', [
            'run_id' => $run->id,
            'user_id' => $run->user_id,
            'session_id' => $session->id,
            'message_id' => $message->id,
            'type' => $type,
        ]);

        return $run->fresh();
    }

    public function appendEvent(CreativeRun|int $run, string $type, array $payload = [], ?int $itemId = null): CreativeEvent
    {
        $runId = $run instanceof CreativeRun ? $run->id : $run;

        return DB::transaction(function () use ($runId, $type, $payload, $itemId): CreativeEvent {
            $locked = CreativeRun::query()->lockForUpdate()->findOrFail($runId);
            $seq = (int) $locked->next_event_seq + 1;
            $locked->next_event_seq = $seq;
            $locked->save();

            return CreativeEvent::create([
                'creative_run_id' => $runId,
                'creative_item_id' => $itemId,
                'seq' => $seq,
                'type' => $type,
                'payload' => $payload ?: null,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * 导演模型完成解析后，把可审核的子项一次性写入。
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function storePlan(CreativeRun $run, array $items, string $provider, string $model, array $result = []): CreativeRun
    {
        $written = DB::transaction(function () use ($run, $items, $provider, $model, $result): bool {
            $locked = CreativeRun::query()->lockForUpdate()->findOrFail($run->id);
            // 幂等保护：只有处于 planning 的 run 才允许写入计划，避免重复投递 / 取消后写回。
            if ($locked->status !== 'planning') {
                return false;
            }

            foreach (array_values($items) as $position => $item) {
                CreativeItem::create([
                    'creative_run_id' => $locked->id,
                    'type' => (string) $item['type'],
                    'position' => (int) ($item['position'] ?? $position),
                    'page_index' => array_key_exists('page_index', $item) ? $item['page_index'] : null,
                    'title' => mb_substr((string) ($item['title'] ?? ''), 0, 160) ?: null,
                    'status' => 'pending',
                    'spec' => $item['spec'] ?? [],
                    'prompt' => $item['prompt'] ?? null,
                    'negative' => $item['negative'] ?? null,
                    'aspect_ratio' => $item['aspect_ratio'] ?? null,
                ]);
            }

            $locked->update([
                'status' => self::STATUS_PLANNED,
                'total_items' => count($items),
                'completed_items' => 0,
                'failed_items' => 0,
                'provider' => $provider,
                'model' => $model,
                'error' => null,
                'result' => $result ?: null,
                'started_at' => $locked->started_at ?: now(),
                'finished_at' => null,
            ]);

            return true;
        });

        if ($written) {
            $this->appendEvent($run, 'run.planned', ['total_items' => count($items)]);
            Log::info('creative.run.planned', [
                'run_id' => $run->id,
                'user_id' => $run->user_id,
                'type' => $run->type,
                'total_items' => count($items),
                'provider' => $provider,
                'model' => $model,
            ]);
        }

        return $run->fresh(['items']);
    }

    public function failPlanning(int $runId, string $message): void
    {
        $failed = DB::transaction(function () use ($runId, $message): bool {
            $run = CreativeRun::query()->lockForUpdate()->find($runId);
            if (! $run || in_array($run->status, [self::STATUS_CANCELLED, self::STATUS_FAILED, self::STATUS_PLANNED, self::STATUS_COMPLETED], true)) {
                return false;
            }
            $run->update([
                'status' => self::STATUS_FAILED,
                'error' => mb_substr($message, 0, 1000),
                'finished_at' => now(),
            ]);

            return true;
        });
        if (! $failed) {
            return;
        }
        $run = CreativeRun::findOrFail($runId);
        $this->appendEvent($run, 'run.failed', ['message' => mb_substr($message, 0, 300)]);
        Log::warning('creative.run.plan_failed', [
            'run_id' => $runId,
            'user_id' => $run->user_id,
            'type' => $run->type,
            'error' => mb_substr($message, 0, 500),
        ]);
    }

    /**
     * 把指定子项（默认所有未完成项）加入生成队列。
     *
     * @param  array<int, int|string>|null  $itemIds
     */
    public function generate(CreativeRun $run, ?array $itemIds = null): CreativeRun
    {
        // 文件删除属于外部副作用，必须在事务提交之后执行，避免事务回滚导致「文件已删、DB 仍指向旧文件」。
        $staleFiles = [];
        $queuedIds = DB::transaction(function () use ($run, $itemIds, &$staleFiles): array {
            $locked = CreativeRun::query()->lockForUpdate()->findOrFail($run->id);
            if (in_array($locked->status, [self::STATUS_QUEUED, self::STATUS_PLANNING], true)) {
                throw ValidationException::withMessages(['run' => ['分镜计划还在生成中，请稍候']]);
            }
            if (in_array($locked->status, [self::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages(['run' => ['已取消的任务不能继续生成']]);
            }
            if ($locked->total_items === 0) {
                throw ValidationException::withMessages(['run' => ['当前任务还没有可生成的子项']]);
            }

            // 指定 item_ids 时允许重画已完成项；不指定时只处理未完成项。
            $allowed = is_array($itemIds) && $itemIds !== []
                ? ['pending', 'failed', 'cancelled', 'completed']
                : ['pending', 'failed', 'cancelled'];
            $query = CreativeItem::query()
                ->where('creative_run_id', $locked->id)
                ->whereIn('status', $allowed);
            if (is_array($itemIds) && $itemIds !== []) {
                $query->whereIn('id', array_map('intval', $itemIds));
            }
            $items = $query->orderBy('position')->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['run' => ['没有可生成的子项']]);
            }

            $ids = [];
            foreach ($items as $item) {
                if ($item->file) {
                    $staleFiles[] = [(string) $item->artifact_type, (string) $item->file];
                }
                $item->update([
                    'status' => 'queued',
                    'error' => null,
                    'file' => null,
                    'artifact_type' => null,
                    'billed_points' => 0,
                    'started_at' => null,
                    'finished_at' => null,
                ]);
                $ids[] = $item->id;
            }
            $locked->update([
                'status' => self::STATUS_GENERATING,
                'started_at' => $locked->started_at ?: now(),
                'finished_at' => null,
                'error' => null,
            ]);

            return $ids;
        });

        foreach ($staleFiles as [$artifactType, $file]) {
            $this->deleteArtifactFile($artifactType, $file);
        }

        $this->appendEvent($run, 'run.generating', ['item_ids' => $queuedIds]);
        foreach ($queuedIds as $itemId) {
            GenerateCreativeItem::dispatch($itemId);
        }
        app(QueueWorkerLauncher::class)->kick();

        Log::info('creative.run.generating', [
            'run_id' => $run->id,
            'user_id' => $run->user_id,
            'item_ids' => $queuedIds,
            'stale_files_removed' => count($staleFiles),
        ]);

        return $run->fresh(['items']);
    }

    public function deleteArtifactFile(?string $artifactType, ?string $file): void
    {
        if (! $file) {
            return;
        }
        $dir = $artifactType === 'audio'
            ? storage_path('app/generations/voices')
            : storage_path('app/generations/images');
        $path = $dir.DIRECTORY_SEPARATOR.basename($file);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function cancel(CreativeRun $run): CreativeRun
    {
        $changed = DB::transaction(function () use ($run): bool {
            $locked = CreativeRun::query()->lockForUpdate()->findOrFail($run->id);
            if (in_array($locked->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true)) {
                return false;
            }
            $locked->items()
                ->whereIn('status', ['pending', 'queued', 'running'])
                ->update(['status' => self::STATUS_CANCELLED, 'finished_at' => now()]);
            $locked->update(['status' => self::STATUS_CANCELLED, 'finished_at' => now()]);

            return true;
        });
        if ($changed) {
            $this->appendEvent($run, 'run.cancelled');
            Log::info('creative.run.cancelled', [
                'run_id' => $run->id,
                'user_id' => $run->user_id,
            ]);
        }

        return $run->fresh(['items']);
    }

    /**
     * 根据子项状态重算聚合进度。每个图片/语音任务结束后都会调用。
     */
    public function syncProgress(int $runId): CreativeRun
    {
        [$status, $total, $completed, $failed] = DB::transaction(function () use ($runId): array {
            $run = CreativeRun::query()->lockForUpdate()->findOrFail($runId);
            $counts = CreativeItem::query()
                ->where('creative_run_id', $run->id)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(fn ($value) => (int) $value)
                ->all();
            $total = array_sum($counts);
            $completed = $counts['completed'] ?? 0;
            $failed = $counts['failed'] ?? 0;
            $cancelled = $counts['cancelled'] ?? 0;
            $active = ($counts['queued'] ?? 0) + ($counts['running'] ?? 0);
            $pending = $counts['pending'] ?? 0;

            if ($run->status === self::STATUS_CANCELLED) {
                $status = self::STATUS_CANCELLED;
            } elseif ($active > 0) {
                $status = self::STATUS_GENERATING;
            } elseif ($total > 0 && $pending === 0) {
                if ($completed === $total) {
                    $status = self::STATUS_COMPLETED;
                } elseif ($completed === 0 && $failed > 0) {
                    $status = self::STATUS_FAILED;
                } elseif ($completed > 0) {
                    $status = self::STATUS_PARTIAL;
                } else {
                    $status = self::STATUS_FAILED;
                }
            } elseif ($completed > 0 || $failed > 0 || $cancelled > 0) {
                // 用户只生成了其中一镜，其余仍是 pending：回到可继续生成的状态。
                $status = self::STATUS_PLANNED;
            } else {
                $status = self::STATUS_PLANNED;
            }

            $finishedAt = in_array($status, self::TERMINAL_STATUSES, true)
                ? ($run->finished_at ?: now())
                : null;
            $run->update([
                'status' => $status,
                'total_items' => $total,
                'completed_items' => $completed,
                'failed_items' => $failed,
                'finished_at' => $finishedAt,
            ]);

            return [$status, $total, $completed, $failed];
        });

        $eventType = match ($status) {
            'completed' => 'run.completed',
            'partial' => 'run.partial',
            'failed' => 'run.failed',
            'planned' => 'run.progress',
            default => 'run.progress',
        };
        $this->appendEvent($runId, $eventType, [
            'status' => $status,
            'total_items' => $total,
            'completed_items' => $completed,
            'failed_items' => $failed,
        ]);

        if (in_array($status, self::TERMINAL_STATUSES, true)) {
            Log::info('creative.run.settled', [
                'run_id' => $runId,
                'status' => $status,
                'total_items' => $total,
                'completed_items' => $completed,
                'failed_items' => $failed,
            ]);
        }

        return CreativeRun::with('items')->findOrFail($runId);
    }
}
