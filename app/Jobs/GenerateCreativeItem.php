<?php

namespace App\Jobs;

use App\Models\AiBillingRecord;
use App\Models\CreativeItem;
use App\Services\BillingService;
use App\Services\CreativeItemGenerationService;
use App\Services\CreativeRunService;
use Illuminate\Support\Facades\Log;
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
        // 超时强杀（SIGALRM）时 generate() 内层的 billing->release 可能来不及执行；
        // 这里按 request_key 前缀兜底释放本子项遗留的 held 计费记录，避免预授权冻结。
        try {
            $heldIds = AiBillingRecord::query()
                ->where('status', 'held')
                ->where('request_key', 'like', 'creative_item:'.$this->itemId.':%')
                ->limit(10)
                ->pluck('id');
            foreach ($heldIds as $recordId) {
                app(BillingService::class)->release((int) $recordId, '生成任务超时或异常终止', 'released');
            }
        } catch (Throwable $releaseError) {
            Log::error('creative.item.failed.release_hold_error', [
                'item_id' => $this->itemId,
                'error' => mb_substr($releaseError->getMessage(), 0, 500),
            ]);
        }
        app(CreativeRunService::class)->syncProgress((int) $item->creative_run_id);
    }
}
