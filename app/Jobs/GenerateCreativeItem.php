<?php

namespace App\Jobs;

use App\Models\CreativeItem;
use App\Services\CreativeItemGenerationService;
use App\Services\CreativeRunService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class GenerateCreativeItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public int $itemId) {}

    public function handle(CreativeItemGenerationService $generator): void
    {
        $generator->generate($this->itemId);
    }

    public function failed(?Throwable $e): void
    {
        $item = CreativeItem::find($this->itemId);
        if (! $item || in_array($item->status, ['completed', 'cancelled'], true)) {
            return;
        }
        $item->update([
            'status' => 'failed',
            'error' => mb_substr($e?->getMessage() ?: '生成任务异常中断', 0, 1000),
            'finished_at' => now(),
        ]);
        app(CreativeRunService::class)->syncProgress((int) $item->creative_run_id);
    }
}
