<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 队列连通性探针任务。
 *
 * 用于在部署环境中验证队列连接是否真正生效：
 *  - 把执行痕迹写入 storage/logs/queue-probe.log
 *  - 在 queue_probe_logs 表里落一行记录
 *
 * 该任务不带模型、不依赖外部服务，因此可以安全地在任何环境触发。
 */
class QueueProbeJob implements ShouldQueue
{
    use Queueable;

    /**
     * 探针标签，方便在日志里区分是哪一次触发。
     */
    public string $tag;

    /**
     * 触发时的连接名。
     */
    public string $connection;

    /**
     * 触发端的进程 ID。
     */
    public string $pid;

    /**
     * @param  string  $tag  本次探针的标识
     * @param  string  $connection  触发时使用的队列连接名
     * @param  string  $pid  触发端进程 ID
     */
    public function __construct(string $tag, string $connection = 'unknown', string $pid = '')
    {
        $this->tag = $tag;
        $this->connection = $connection;
        $this->pid = $pid;
    }

    /**
     * 执行探针。
     */
    public function handle(): void
    {
        $stamp = now()->toDateTimeString();
        $workerPid = getmypid();

        $line = sprintf(
            '[%s] tag=%s connection=%s trigger_pid=%s worker_pid=%s',
            $stamp,
            $this->tag,
            $this->connection,
            $this->pid,
            $workerPid,
        );

        Log::channel('single')->info($line);
        @file_put_contents(storage_path('logs/queue-probe.log'), $line.PHP_EOL, FILE_APPEND);

        try {
            DB::table('queue_probe_logs')->insert([
                'tag' => $this->tag,
                'connection' => $this->connection,
                'trigger_pid' => $this->pid,
                'worker_pid' => (string) $workerPid,
                'executed_at' => $stamp,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            @file_put_contents(
                storage_path('logs/queue-probe.log'),
                '[DB-ERROR] '.$e->getMessage().PHP_EOL,
                FILE_APPEND
            );
        }
    }
}
