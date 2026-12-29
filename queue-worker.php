<?php

/**
 * Laravel 队列 worker 统一入口（供 cron 兜底 与 入队即触发 共用）。
 *
 * 背景：
 *  - hPanel 定时任务的「命令」字段上限 255 字符，完整的 artisan 命令放不下；
 *  - hPanel 强制拼接的前缀是 /usr/bin/php（PHP 8.2），而本项目要求 PHP >= 8.3，
 *    直接用 8.2 跑 artisan 会被 Composer 的 platform check 拒绝（exit 255）。
 *
 * 因此：入口用 PHP 8.3 启动本脚本，脚本内部再切换到 8.3 执行 queue:work。
 * Hostinger CLI 禁用了 exec / shell_exec / system，故全程使用 proc_open。
 *
 * 混合触发模型（见 config/queue.php 的 creative_worker）：
 *  - 派发 Job 后，QueueWorkerLauncher 在响应发送后主动拉起一次本脚本，
 *    消除 cron 每分钟整分带来的 0~60s 随机等待；
 *  - cron 每分钟仍拉起本脚本作兜底，防止漏触发；
 *  - 两者共用本脚本的 flock 并发闸门，不会叠加进程数。
 *
 * 两个硬约束：
 *  - 并发上限：QUEUE_MAX_WORKERS（默认 1），通过 QueueWorkerGate 的 flock slot 控制；
 *  - 超时终止：QUEUE_WORKER_MAX_RUNTIME（默认 300s）墙钟上限，到达后强杀子进程；
 *    单任务层由 Job timeout=110s 与 worker --timeout=120 通过 SIGALRM 触发 failed()，
 *    保证计费 hold 释放、状态机不卡死。
 */

require_once __DIR__.'/app/Services/QueueWorkerGate.php';

use App\Services\QueueWorkerGate;

$base = __DIR__;

chdir($base) || exit(1);

$logFile = $base.'/storage/logs/queue-worker.log';
$lockDir = $base.'/storage/framework/queue-locks';

/**
 * 轻量读取 .env（不 bootstrap Laravel，避免 PHP 8.2 platform check）。
 */
$readEnv = static function (string $key, $default) use ($base): string {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $envFile = $base.'/.env';
        if (is_file($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                    continue;
                }
                $eq = strpos($line, '=');
                if ($eq === false) {
                    continue;
                }
                $k = trim(substr($line, 0, $eq));
                $v = trim(substr($line, $eq + 1));
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $cache[$k] = $v;
            }
        }
    }
    $v = getenv($key);
    if ($v !== false && $v !== '') {
        return $v;
    }

    return $cache[$key] ?? (string) $default;
};

$maxWorkers = max(1, (int) $readEnv('QUEUE_MAX_WORKERS', 1));
$maxRuntime = max(30, (int) $readEnv('QUEUE_WORKER_MAX_RUNTIME', 300));

$gate = new QueueWorkerGate($lockDir, $logFile, $maxWorkers);

// 并发闸门：抢不到 slot 说明已有 worker 在跑，静默退出（由它消费队列）。
if ($gate->acquireSlot() === null) {
    exit(0);
}

try {
    // 挑选与站点一致的 PHP 8.3 CLI 可执行文件。
    $phpBinary = PHP_BINARY;

    if (! str_starts_with(PHP_VERSION, '8.3')) {
        $candidates = [
            '/opt/alt/php83/usr/bin/php',
            '/usr/local/lsphp/lsphp.sh',
        ];

        foreach ($candidates as $candidate) {
            if (! is_executable($candidate)) {
                continue;
            }
            $descriptors = [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = @proc_open(
                escapeshellarg($candidate).' -r '.escapeshellarg('echo PHP_VERSION;'),
                $descriptors,
                $pipes
            );
            if (! is_resource($process)) {
                continue;
            }
            $version = trim(stream_get_contents($pipes[1]) ?: '');
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            if (str_starts_with($version, '8.3')) {
                $phpBinary = $candidate;
                break;
            }
        }
    }

    $command = escapeshellarg($phpBinary)
        .' artisan queue:work'
        .' --stop-when-empty'
        .' --tries=1'
        .' --timeout=120';

    $result = $gate->supervise($command, $base, $maxRuntime);
    if ($result['timed_out']) {
        $gate->log('worker 被墙钟超时终止（并发上限='.$maxWorkers.'，墙钟上限='.$maxRuntime.'s）');
    }
} finally {
    $gate->releaseSlot();
}
