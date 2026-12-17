<?php

/**
 * Laravel 队列 worker 启动脚本（供 Hostinger cron 调用）。
 *
 * 为什么需要这个文件：
 *  - hPanel 定时任务的「命令」字段上限 255 字符，完整 artisan 命令放不下；
 *  - Hostinger 共享主机的 /usr/bin/php 是 8.2，与网站运行版本 8.3 不一致，
 *    用 8.2 跑 Laravel 13 队列可能因依赖版本差异出问题。
 *
 * 因此把逻辑收进本文件，cron 只需一条短命令。hPanel 的 PHP 模式会自动拼接
 * 「/usr/bin/php /home/u170293641/」前缀，所以这里用相对路径即可：
 *   domains/<domain>/public_html/queue-worker.php
 *
 * 执行策略：
 *  - 优先使用 PHP 8.3 CLI（与站点 Web 版本一致）；当前进程不是 8.3 时自动切换；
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

        $version = [];
        @exec($candidate.' -r "echo PHP_VERSION;" 2>/dev/null', $version);

        if (($version[0] ?? '') === '8.3.37') {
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

$process = proc_open($command, $descriptors, $pipes, $base);

if (! is_resource($process)) {
    file_put_contents(
        $logFile,
        '['.date('Y-m-d H:i:s').'] 无法启动 queue:work（php='.$phpBinary.'）'.PHP_EOL,
        FILE_APPEND
    );
    exit(1);
}

exit(proc_close($process));
