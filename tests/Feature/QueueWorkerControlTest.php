<?php

namespace Tests\Feature;

use App\Services\QueueWorkerGate;
use App\Services\QueueWorkerLauncher;
use Tests\TestCase;

/**
 * 混合队列触发的两个硬约束验证：
 *  1. 并发数量不超过机器处理上限（flock slot 闸门）
 *  2. 超时能自动终止任务（墙钟守护 SIGTERM→SIGKILL）+ 上游 HTTP 超时收敛 < Job timeout
 */
class QueueWorkerControlTest extends TestCase
{
    private string $tmpDir;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qw-gate-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->logFile = $this->tmpDir.DIRECTORY_SEPARATOR.'worker.log';
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    public function test_gate_enforces_concurrency_limit(): void
    {
        $gateA = new QueueWorkerGate($this->tmpDir, $this->logFile, 2);
        $gateB = new QueueWorkerGate($this->tmpDir, $this->logFile, 2);
        $gateC = new QueueWorkerGate($this->tmpDir, $this->logFile, 2);

        $this->assertSame(0, $gateA->acquireSlot());
        $this->assertSame(1, $gateB->acquireSlot());
        // 已达上限 2，第三个实例必须拿不到 slot
        $this->assertNull($gateC->acquireSlot());

        // 释放一个后，第三个实例可立即补位
        $gateA->releaseSlot();
        $this->assertSame(0, $gateC->acquireSlot());

        $gateB->releaseSlot();
        $gateC->releaseSlot();
    }

    public function test_gate_single_worker_blocks_second_instance(): void
    {
        $first = new QueueWorkerGate($this->tmpDir, $this->logFile, 1);
        $second = new QueueWorkerGate($this->tmpDir, $this->logFile, 1);

        $this->assertSame(0, $first->acquireSlot());
        $this->assertNull($second->acquireSlot());

        $first->releaseSlot();
        $this->assertSame(0, $second->acquireSlot());
        $second->releaseSlot();
    }

    public function test_supervise_terminates_timed_out_child_process(): void
    {
        $gate = new QueueWorkerGate($this->tmpDir, $this->logFile, 1);
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('sleep(30);');

        $started = microtime(true);
        $result = $gate->supervise($command, $this->tmpDir, 1, 1);
        $elapsed = microtime(true) - $started;

        $this->assertTrue($result['timed_out'], '超时后应标记 timed_out');
        $this->assertFalse($result['running'], '子进程应被终止');
        $this->assertLessThan(8, $elapsed, '应在墙钟上限+宽限内终止，而不是等满 30 秒');
        $this->assertStringContainsString('墙钟上限', (string) @file_get_contents($this->logFile));
    }

    public function test_supervise_returns_normally_when_child_finishes_quickly(): void
    {
        $gate = new QueueWorkerGate($this->tmpDir, $this->logFile, 1);
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('echo 1;');

        $result = $gate->supervise($command, $this->tmpDir, 10, 1);

        $this->assertFalse($result['timed_out']);
        $this->assertFalse($result['running']);
        $this->assertSame(0, $result['exit_code']);
    }

    public function test_upstream_http_timeouts_are_below_job_timeout(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Services/MiniMaxMediaService.php');
        $this->assertNotFalse($source);

        // 提取所有 ->timeout(N) 与 postJson(..., N) 的秒数，必须小于 Job timeout(110s)
        preg_match_all('/->timeout\((\d+)\)/', $source, $m1);
        preg_match_all('/postJson\([^;]*?,\s*(\d+)\s*[,)]/s', $source, $m2);
        $values = array_merge($m1[1] ?? [], $m2[1] ?? []);
        $this->assertNotEmpty($values, '应能解析到上游超时配置');

        foreach ($values as $seconds) {
            $this->assertLessThan(110, (int) $seconds, "上游 HTTP 超时 {$seconds}s 必须小于 Job timeout 110s");
        }
    }

    public function test_queue_config_exposes_hard_limits(): void
    {
        $config = require dirname(__DIR__, 2).'/config/queue.php';
        $cw = $config['creative_worker'];

        $this->assertGreaterThanOrEqual(1, $cw['max_workers']);
        $this->assertLessThanOrEqual(4, $cw['max_workers'], '共享主机并发上限不应过高');
        $this->assertGreaterThan(110, $cw['max_runtime'], '墙钟上限应大于单 Job 110s 超时');
        $this->assertArrayHasKey('kick_enabled', $cw);
    }

    public function test_launcher_kick_is_safe_to_call(): void
    {
        $launcher = new QueueWorkerLauncher();
        // 在测试环境（QUEUE_KICK_ENABLED=false）下应静默返回，不派生进程
        $launcher->kick();
        $this->assertTrue(true);
    }
}
