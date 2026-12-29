<?php

namespace App\Services;

/**
 * 队列 worker 的并发闸门与墙钟守护（纯 PHP，不依赖 Laravel 容器）。
 *
 * 供 queue-worker.php 直接 require，以便在 PHP 8.2 宿主下也能轻量运行，
 * 避免 bootstrap Laravel 触发 Composer 的 PHP >= 8.3 platform check。
 *
 * 两个硬约束：
 *  1. 并发上限：flock 非阻塞抢占 maxWorkers 个 slot 文件，抢不到即静默退出，
 *     保证同时运行的 worker 进程数绝不超过机器处理上限。进程退出时锁自动释放。
 *  2. 超时终止：supervise() 监控子进程墙钟时间，超过上限先 SIGTERM、宽限后
 *     SIGKILL，防止卡死或队列持续有新任务时长期占用共享主机资源。
 */
class QueueWorkerGate
{
    /** @var resource|null 当前持有的 slot 锁句柄 */
    private $slotHandle = null;

    private ?int $slotIndex = null;

    public function __construct(
        private string $lockDir,
        private string $logFile,
        private int $maxWorkers = 1,
    ) {
        $this->maxWorkers = max(1, $maxWorkers);
    }

    /**
     * 抢占一个并发 slot。返回获得的 slot 编号（0 起），全部占满返回 null。
     * 调用方拿到 null 应直接退出，由已在运行的 worker 消费队列。
     */
    public function acquireSlot(): ?int
    {
        if (! is_dir($this->lockDir) && ! @mkdir($this->lockDir, 0755, true) && ! is_dir($this->lockDir)) {
            $this->log('无法创建并发锁目录: '.$this->lockDir);

            return null;
        }

        for ($i = 0; $i < $this->maxWorkers; $i++) {
            $path = $this->lockDir.DIRECTORY_SEPARATOR.'worker-'.$i.'.lock';
            $handle = @fopen($path, 'c');
            if (! is_resource($handle)) {
                continue;
            }
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->slotHandle = $handle;
                $this->slotIndex = $i;

                return $i;
            }
            fclose($handle);
        }

        return null;
    }

    public function releaseSlot(): void
    {
        if (is_resource($this->slotHandle)) {
            flock($this->slotHandle, LOCK_UN);
            fclose($this->slotHandle);
        }
        $this->slotHandle = null;
        $this->slotIndex = null;
    }

    public function slotIndex(): ?int
    {
        return $this->slotIndex;
    }

    /**
     * 在墙钟上限内监督子进程执行命令；超时先 SIGTERM、宽限后 SIGKILL。
     *
     * @return array{running:bool, exit_code:int|null, timed_out:bool}
     */
    public function supervise(string $command, string $cwd, int $maxRuntimeSeconds, int $graceSeconds = 10): array
    {
        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $this->logFile, 'a'],
            2 => ['file', $this->logFile, 'a'],
        ];
        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes, $cwd);
        if (! is_resource($process)) {
            $this->log('无法启动 worker 子进程');

            return ['running' => false, 'exit_code' => null, 'timed_out' => false];
        }

        $deadline = microtime(true) + max(1, $maxRuntimeSeconds);
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exitCode = $status['exitcode'];

                return ['running' => false, 'exit_code' => $exitCode, 'timed_out' => $timedOut];
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                $this->log('worker 达到墙钟上限 '.$maxRuntimeSeconds.'s，发送 SIGTERM');
                proc_terminate($process, 15);

                $graceDeadline = microtime(true) + max(0, $graceSeconds);
                while (microtime(true) < $graceDeadline) {
                    usleep(200000);
                    $status = proc_get_status($process);
                    if (! $status['running']) {
                        break;
                    }
                }
                $status = proc_get_status($process);
                if ($status['running']) {
                    $this->log('SIGTERM 宽限后仍未退出，发送 SIGKILL');
                    proc_terminate($process, 9);
                }
                proc_close($process);

                return ['running' => false, 'exit_code' => null, 'timed_out' => true];
            }
            usleep(500000);
        }
    }

    public function log(string $message): void
    {
        $dir = dirname($this->logFile);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(
            $this->logFile,
            '['.date('Y-m-d H:i:s').'] [pid='.getmypid().'] '.$message.PHP_EOL,
            FILE_APPEND
        );
    }
}
