<?php

/**
 * Laravel 队列 worker 启动脚本（供 Hostinger cron 调用）。
 *
 * 为什么需要这个文件：
 *  - hPanel 的定时任务「命令」字段上限 255 字符，完整的 artisan 命令放不下；
 *  - Hostinger 共享主机的 /usr/bin/php 是 8.2，与网站运行版本 8.3 不一致。
 *
 * 因此把逻辑收进本文件，cron 只需一条短命令：
 *   /opt/alt/php83/usr/bin/php /home/u170293641/domains/able-lightslategray-grasshopper-79.hostingersite.com/public_html/queue-worker.php
 *
 * 执行策略：
 *  - --stop-when-empty：处理完队列立即退出，不占用共享主机的常驻进程资源
 *  - --tries=1：失败即记录到 failed_jobs，避免反复重试拖垮共享主机
 *  - --timeout=120：单个任务最长 120 秒，超时由 worker 回收
 */

$base = __DIR__;

chdir($base) || exit(1);

$php = PHP_BINARY;

$command = escapeshellarg($php)
    .' artisan queue:work'
    .' --stop-when-empty'
    .' --tries=1'
    .' --timeout=120';

$logFile = $base.'/storage/logs/queue-worker.log';

$descriptors = [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', $logFile, 'a'],
    2 => ['file', $logFile, 'a'],
];

@mkdir(dirname($logFile), 0755, true);

$process = proc_open($command, $descriptors, $pipes, $base);

if (! is_resource($process)) {
    file_put_contents(
        $logFile,
        '['.date('Y-m-d H:i:s').'] 无法启动 queue:work'.PHP_EOL,
        FILE_APPEND
    );
    exit(1);
}

exit(proc_close($process));
