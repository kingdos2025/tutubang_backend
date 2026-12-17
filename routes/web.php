<?php

use App\Jobs\QueueProbeJob;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| 队列连通性探针（临时，验证完成后移除）
|--------------------------------------------------------------------------
|
| 用于验证 deferred / background 两种队列连接在当前部署环境中是否真正可用。
|
*/

Route::get('/_queue-probe/logs', function () {
    // 支持 ?reset=1 清空日志，获得干净基线
    if (request()->has('reset')) {
        @file_put_contents(storage_path('logs/queue-probe.log'), '');
    }

    $log = @file_get_contents(storage_path('logs/queue-probe.log')) ?: '(探针日志不存在)';

    return response()->json([
        'ok' => true,
        'server_time' => now()->toDateTimeString(),
        'probe_log' => $log,
    ]);
});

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
| 探针日志读取（临时）
|--------------------------------------------------------------------------
*/

Route::get('/_queue-probe/logs', function () {
    $log = @file_get_contents(storage_path('logs/queue-probe.log')) ?: '(探针日志不存在)';

    return response()->json([
        'ok' => true,
        'probe_log' => $log,
        'server_time' => now()->toDateTimeString(),
    ]);
});
