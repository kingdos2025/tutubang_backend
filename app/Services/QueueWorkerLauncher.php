<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * 入队即触发：在 HTTP 响应发送后主动拉起一次 queue-worker.php。
 *
 * 目的：消除 cron 每分钟整分带来的 0~60s 随机等待。派发 Job 后调用 kick()，
 * 通过 Laravel 的 defer() 在响应发送后以 fire-and-forget 方式派生独立进程；
 * 并发上限与墙钟超时由 queue-worker.php 的 QueueWorkerGate 统一控制，
 * 因此「入队即触发」与「cron 兜底」同时存在也不会超过机器处理上限。
 */
class QueueWorkerLauncher
{
    /**
     * 请求内派发 Job 后调用；注册一个响应后回调。
     *
     * 不做进程级去重（PHP-FPM 常驻进程会跨请求保留静态变量，导致后续请求
     * 不再触发）；重复拉起的进程会由 queue-worker.php 的 flock 闸门立即拒绝，
     * 不会叠加并发或重复消费。
     */
    public function kick(): void
    {
        if (! config('queue.creative_worker.kick_enabled', true)) {
            return;
        }

        $script = base_path('queue-worker.php');
        if (! is_file($script) || DIRECTORY_SEPARATOR === '\\') {
            return;
        }

        $phpBinary = $this->phpBinary();
        $logFile = storage_path('logs/queue-worker.log');

        defer(function () use ($phpBinary, $script, $logFile): void {
            try {
                // 末尾 & 让 shell 立即返回；子进程 stdio 全部重定向到文件，
                // 不继承父进程 pipe，避免 proc_close 等待 worker 完成而阻塞响应。
                $command = escapeshellarg($phpBinary)
                    .' '.escapeshellarg($script)
                    .' >> '.escapeshellarg($logFile).' 2>&1 &';
                $descriptors = [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ];
                $pipes = [];
                $process = @proc_open($command, $descriptors, $pipes, base_path());
                if (is_resource($process)) {
                    proc_close($process);
                }
            } catch (\Throwable $e) {
                Log::warning('creative.queue.kick_failed', [
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);
            }
        });
    }

    protected function phpBinary(): string
    {
        $candidates = ['/opt/alt/php83/usr/bin/php', '/usr/local/lsphp/lsphp.sh'];
        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return PHP_BINARY;
    }
}
