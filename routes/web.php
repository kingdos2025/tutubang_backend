<?php

use App\Jobs\QueueProbeJob;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| 队列连通性探针（临时）
|--------------------------------------------------------------------------
|
| 用于验证 deferred / background / database 三种队列连接在当前部署环境中
| 是否真正可用。验证完成后应移除本段路由。
|
*/

Route::get('/_queue-probe/{driver}', function (string $driver) {
    $allowed = ['deferred', 'background', 'database', 'sync'];

    if (! in_array($driver, $allowed, true)) {
        return response()->json([
            'ok' => false,
            'error' => 'unsupported driver',
            'allowed' => $allowed,
        ], 400);
    }

    $tag = 'probe-'.now()->format('YmdHis').'-'.substr(bin2hex(random_bytes(4)), 0, 6);
    $pid = (string) getmypid();

    $started = microtime(true);

    try {
        QueueProbeJob::dispatch($tag, $driver, $pid)->onConnection($driver);
    } catch (\Throwable $e) {
        return response()->json([
            'ok' => false,
            'driver' => $driver,
            'tag' => $tag,
            'error' => get_class($e).': '.$e->getMessage(),
        ], 500);
    }

    return response()->json([
        'ok' => true,
        'driver' => $driver,
        'tag' => $tag,
        'trigger_pid' => $pid,
        'dispatch_ms' => round((microtime(true) - $started) * 1000, 2),
        'note' => '任务已派发；若为 deferred/background，响应后应立即执行',
    ]);
});

/*
|--------------------------------------------------------------------------
| 临时维护路由（验证用，验证后立即删除）
|--------------------------------------------------------------------------
*/

Route::get('/_probe/migrate', function () {
    \Artisan::call('migrate', ['--force' => true]);

    return response()->json([
        'ok' => true,
        'output' => \Artisan::output(),
    ]);
});

Route::get('/_probe/logs', function () {
    return response()->json([
        'ok' => true,
        'probe_log' => @file_get_contents(storage_path('logs/queue-probe.log')) ?: '',
        'db_rows' => (function () {
            try {
                return \Illuminate\Support\Facades\DB::table('queue_probe_logs')
                    ->orderByDesc('id')->limit(20)->get();
            } catch (\Throwable $e) {
                return ['error' => $e->getMessage()];
            }
        })(),
    ]);
});

Route::get('/_probe/work', function () {
    // 等价于 cron 中执行的 php artisan queue:work --stop-when-empty
    \Artisan::call('queue:work', [
        '--stop-when-empty' => true,
        '--tries' => 1,
        '--timeout' => 120,
    ]);

    return response()->json([
        'ok' => true,
        'output' => \Artisan::output(),
        'pending' => (function () {
            try {
                return \Illuminate\Support\Facades\DB::table('jobs')->count();
            } catch (\Throwable $e) {
                return 'error: '.$e->getMessage();
            }
        })(),
    ]);
});

Route::get('/_probe/phpcli', function () {
    // 探测服务器上可用的 PHP CLI 路径与版本，供 cron 命令选用
    $candidates = [
        '/usr/bin/php',
        '/opt/alt/php83/usr/bin/php',
        '/opt/alt/php82/usr/bin/php',
        '/opt/alt/php81/usr/bin/php',
        '/opt/alt/php80/usr/bin/php',
        '/usr/local/bin/php',
    ];

    $results = [];
    foreach ($candidates as $bin) {
        $out = [];
        $code = 0;
        @exec($bin.' -v 2>&1', $out, $code);
        $results[] = [
            'bin' => $bin,
            'exists' => is_executable($bin),
            'code' => $code,
            'version' => $out[0] ?? null,
        ];
    }

    return response()->json([
        'ok' => true,
        'php_binary_web' => PHP_BINARY,
        'php_version_web' => PHP_VERSION,
        'base_path' => base_path(),
        'home' => getenv('HOME'),
        'candidates' => $results,
        'proc_open' => function_exists('proc_open'),
        'disable_functions' => array_map('trim', explode(',', (string) ini_get('disable_functions'))),
    ]);
});

Route::get('/_probe/artisan', function () {
    // 用各 PHP CLI 实际执行 artisan，验证兼容性（cron 走的是 /usr/bin/php = 8.2）
    $base = base_path();
    $bins = ['/usr/bin/php', '/opt/alt/php83/usr/bin/php'];

    $results = [];
    foreach ($bins as $bin) {
        $out = [];
        $code = 0;
        @exec($bin.' artisan --version 2>&1', $out, $code);
        $results[] = [
            'bin' => $bin,
            'exit' => $code,
            'output' => implode("\n", array_slice($out, 0, 6)),
        ];
    }

    // 同时验证 queue:work 能否用 8.2 拉起
    $out2 = [];
    $code2 = 0;
    @exec('/usr/bin/php artisan queue:work --stop-when-empty --tries=1 --timeout=60 2>&1', $out2, $code2);
    $results[] = [
        'bin' => '/usr/bin/php (queue:work 测试)',
        'exit' => $code2,
        'output' => implode("\n", array_slice($out2, 0, 10)),
    ];

    return response()->json([
        'ok' => true,
        'base_path' => $base,
        'results' => $results,
    ]);
});

Route::get('/_probe/worker', function () {
    // 模拟 cron 的真实执行路径：用 /usr/bin/php (8.2) 运行 queue-worker.php
    $base = base_path();
    $script = $base.'/queue-worker.php';

    $out = [];
    $code = 0;
    @exec('/usr/bin/php '.escapeshellarg($script).' 2>&1', $out, $code);

    $logFile = $base.'/storage/logs/queue-worker.log';
    $log = @file_get_contents($logFile) ?: '(日志不存在)';

    // 分步诊断：8.2 CLI 能否跑内联代码、能否解析该脚本文件
    $diag = [];

    $o1 = [];
    $c1 = 0;
    @exec('/usr/bin/php -r "echo \"INLINE_OK_\".PHP_VERSION;" 2>&1', $o1, $c1);
    $diag[] = ['inline', 'exit' => $c1, 'out' => implode(' | ', $o1)];

    $o2 = [];
    $c2 = 0;
    @exec('/usr/bin/php -l '.escapeshellarg($script).' 2>&1', $o2, $c2);
    $diag[] = ['lint', 'exit' => $c2, 'out' => implode(' | ', $o2)];

    $o3 = [];
    $c3 = 0;
    @exec('/usr/bin/php -r "echo @file_put_contents(\''.escapeshellarg('/tmp/wtest.txt').'\',\'X\'); echo file_exists(\''.escapeshellarg('/tmp/wtest.txt').'\')?\'WRITABLE\':\'NOT\';" 2>&1', $o3, $c3);
    $diag[] = ['write_tmp', 'exit' => $c3, 'out' => implode(' | ', $o3)];

    $o4 = [];
    $c4 = 0;
    @exec('/usr/bin/php -r "echo function_exists(\'proc_open\')?\'PO_OK\':\'PO_MISSING\';" 2>&1', $o4, $c4);
    $diag[] = ['proc_open_82', 'exit' => $c4, 'out' => implode(' | ', $o4)];

    $o5 = [];
    $c5 = 0;
    @exec('/usr/bin/php -r "echo ini_get(\'disable_functions\');" 2>&1', $o5, $c5);
    $diag[] = ['disable_functions_82', 'exit' => $c5, 'out' => implode(' | ', $o5)];

    return response()->json([
        'ok' => true,
        'exit' => $code,
        'stdout' => implode("\n", array_slice($out, 0, 20)),
        'worker_log' => implode("\n", array_slice(explode("\n", $log), -25)),
        'diag' => $diag,
        'pending' => (function () {
            try {
                return \Illuminate\Support\Facades\DB::table('jobs')->count();
            } catch (\Throwable $e) {
                return 'error: '.$e->getMessage();
            }
        })(),
    ]);
});
