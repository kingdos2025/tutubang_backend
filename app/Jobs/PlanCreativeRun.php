<?php

namespace App\Jobs;

use App\Services\CreativeRunService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class PlanCreativeRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public int $runId) {}

    public function handle(\App\Services\CreativePlanningService $planner): void
    {
        $planner->plan($this->runId);
    }

    public function failed(?Throwable $e): void
    {
        app(CreativeRunService::class)->failPlanning($this->runId, $e?->getMessage() ?: 'AI 创作计划生成失败');
    }
}
