<?php

/**
 * Laravel 队列 worker 启动脚本（供 Hostinger 定时任务调用）。
 *
 * 背景：
 *  - hPanel 定时任务的「命令」字段上限 255 字符，完整的 artisan 命令放不下；
 *  - hPanel 强制拼接的前缀是 /usr/bin/php（PHP 8.2），而本项目要求 PHP >= 8.3，
 *    直接用 8.2 跑 artisan 会被 Composer 的 platform check 拒绝（exit 255）。
 *
 * 因此：cron 用 hPanel 的默认前缀启动本脚本（8.2 即可），脚本内部再切换到
 * PHP 8.3 去真正执行 queue:work。
 *
 * 注意：Hostinger 的 CLI 环境禁用了 exec / shell_exec / system，
 * 所以本脚本一律使用 proc_open（未被禁用）。
 *
 * hPanel 的 PHP 模式会自动拼接「/usr/bin/php /home/u170293641/」，命令填相对路径：
 *   domains/<domain>/public_html/queue-worker.php
 *
 * 执行策略：
 *  - 优先使用 PHP 8.3 CLI（与站点 Web 版本一致）；
 *  - --stop-when-empty：处理完队列立即退出，不占用共享主机的常驻进程资源；
 *  - --tries=1：失败即写入 failed_jobs，避免反复重试拖垮共享主机；
 *  - --timeout=120：单个任务最长 120 秒，超时由 worker 回收。
 */

$base = __DIR__;

chdir($base) || exit(1);

$logFile = $base.'/storage/logs/queue-worker.log';

@mkdir(dirname($logFile), 0755, true);

/**
 * 挑选与站点一致的 PHP 8.3 CLI 可执行文件。
 */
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

        // 用 proc_open 探测版本（CLI 环境禁用 exec/shell_exec/system）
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

$descriptors = [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', $logFile, 'a'],
    2 => ['file', $logFile, 'a'],
];

$process = @proc_open($command, $descriptors, $pipes, $base);

if (! is_resource($process)) {
    file_put_contents(
        $logFile,
        '['.date('Y-m-d H:i:s').'] 无法启动 queue:work（php='.$phpBinary.'）'.PHP_EOL,
        FILE_APPEND
    );
    exit(1);
}

exit(proc_close($process));
