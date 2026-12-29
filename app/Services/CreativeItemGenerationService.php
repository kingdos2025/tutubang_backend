<?php

namespace App\Services;

use App\Models\ApiConnection;
use App\Models\CharacterVoiceBinding;
use App\Models\CreativeItem;
use App\Models\CreativeRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 生成单个创作子项（一张分镜、一格漫画、一段配音），独立计费、独立失败。
 */
class CreativeItemGenerationService
{
    public function __construct(
        protected CreativeRunService $runs,
        protected BillingService $billing,
        protected MiniMaxMediaService $media,
    ) {}

    public function generate(int $itemId): void
    {
        $item = CreativeItem::with('run.session.character')->find($itemId);
        if (! $item || ! $item->run) {
            return;
        }
        $run = $item->run;
        if ($run->status === 'cancelled') {
            return;
        }

        $started = DB::transaction(function () use ($item, $run): bool {
            $locked = CreativeItem::query()->lockForUpdate()->findOrFail($item->id);
            $lockedRun = CreativeRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($lockedRun->status === 'cancelled' || $locked->status !== 'queued') {
                return false;
            }
            $locked->update([
                'status' => 'running',
                'started_at' => now(),
                'finished_at' => null,
                'error' => null,
            ]);
            if (! in_array($lockedRun->status, ['generating'], true)) {
                $lockedRun->update(['status' => 'generating', 'started_at' => $lockedRun->started_at ?: now(), 'finished_at' => null]);
            }

            return true;
        });
        if (! $started) {
            return;
        }
        $item->refresh();
        $run->refresh();
        $this->runs->appendEvent($run, 'item.started', ['type' => $item->type, 'title' => $item->title], $item->id);

        $started = microtime(true);
        try {
            if ($item->type === 'clip') {
                $result = $this->generateVoice($item, $run);
            } else {
                $result = $this->generateImage($item, $run);
            }
            // 上游调用可能耗时数十秒，期间用户可能取消任务：写回前必须在事务内再次确认未取消，
            // 否则会把 cancelled 覆盖为 completed 并对已取消任务扣费 / 留下孤儿文件。
            $stillActive = DB::transaction(function () use ($item, $run, $result): bool {
                $lockedItem = CreativeItem::query()->lockForUpdate()->findOrFail($item->id);
                $lockedRun = CreativeRun::query()->lockForUpdate()->findOrFail($run->id);
                if ($lockedRun->status === CreativeRunService::STATUS_CANCELLED
                    || $lockedItem->status === CreativeRunService::STATUS_CANCELLED) {
                    return false;
                }
                $lockedItem->update([
                    'status' => 'completed',
                    'artifact_type' => $result['artifact_type'],
                    'file' => $result['file'],
                    'billed_points' => $result['billed_points'],
                    'error' => null,
                    'finished_at' => now(),
                ]);

                return true;
            });
            if (! $stillActive) {
                $this->runs->deleteArtifactFile($result['artifact_type'], $result['file']);
                $this->runs->appendEvent($run, 'item.cancelled', [
                    'type' => $item->type,
                    'title' => $item->title,
                ], $item->id);

                return;
            }
            $this->runs->appendEvent($run, 'item.completed', [
                'type' => $item->type,
                'title' => $item->title,
                'artifact_type' => $result['artifact_type'],
                'billed_points' => $result['billed_points'],
            ], $item->id);
            Log::info('creative.item.completed', [
                'run_id' => $run->id,
                'item_id' => $item->id,
                'user_id' => $run->user_id,
                'type' => $item->type,
                'artifact_type' => $result['artifact_type'],
                'billed_points' => $result['billed_points'],
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage() ?: '生成失败', 0, 1000);
            // 已被取消的 item 不覆盖为 failed
            DB::transaction(function () use ($item, $message): void {
                $lockedItem = CreativeItem::query()->lockForUpdate()->findOrFail($item->id);
                if ($lockedItem->status === CreativeRunService::STATUS_CANCELLED) {
                    return;
                }
                $lockedItem->update([
                    'status' => 'failed',
                    'error' => $message,
                    'finished_at' => now(),
                ]);
            });
            $this->runs->appendEvent($run, 'item.failed', [
                'type' => $item->type,
                'title' => $item->title,
                'message' => mb_substr($message, 0, 300),
            ], $item->id);
            Log::warning('creative.item.failed', [
                'run_id' => $run->id,
                'item_id' => $item->id,
                'user_id' => $run->user_id,
                'type' => $item->type,
                'error' => $message,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
        } finally {
            $this->runs->syncProgress($run->id);
        }
    }

    /**
     * @return array{artifact_type:string,file:string,billed_points:int}
     */
    protected function generateImage(CreativeItem $item, CreativeRun $run): array
    {
        $params = $run->params ?: [];
        // 与消息级生图保持一致：按本次选中的 image_model 找到所属服务商，而不是固定取优先级最高的 MiniMax。
        [$connection, $model] = $this->resolveMediaTarget(
            ApiConnection::TYPE_IMAGE,
            isset($params['image_model']) ? (string) $params['image_model'] : null,
            $run->tenant_id,
        );
        $media = $this->media->using($connection);
        if (! $media->configured()) {
            throw new RuntimeException('未配置可用的生图模型连接或 API Key');
        }
        $aspect = (string) ($item->aspect_ratio ?: '1:1');
        if (! in_array($aspect, MiniMaxMediaService::ASPECT_RATIOS, true)) {
            $aspect = '1:1';
        }
        $prompt = trim((string) $item->prompt);
        if ($prompt === '') {
            throw new RuntimeException('这个镜头缺少生图提示词');
        }
        $finalPrompt = mb_substr(trim($prompt.($item->negative ? "\nAvoid: ".$item->negative : '')), 0, 1500);
        $user = User::findOrFail($run->user_id);
        $record = $this->billing->holdMediaUsage(
            $user,
            $model,
            'image',
            1,
            'creative_item:'.$item->id.':image:'.Str::uuid(),
            'creative_image',
            [
                'provider' => $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
                'api_connection_id' => $connection?->id,
                'chat_session_id' => $run->chat_session_id,
                'chat_message_id' => $run->chat_message_id,
            ],
        );
        try {
            $result = $media->generateImages($finalPrompt, $model, $aspect, 1, false);
            $files = is_array($result['files'] ?? null) ? $result['files'] : [];
            if ($files === []) {
                throw new RuntimeException('图像接口没有返回图片');
            }
            $this->assertNotCancelled($run, $item);
            $settled = $this->billing->settleMedia($record->id, 1);

            return [
                'artifact_type' => 'image',
                'file' => (string) $files[0],
                'billed_points' => (int) $settled->rounded_points,
            ];
        } catch (Throwable $e) {
            try {
                $this->billing->release($record->id, mb_substr($e->getMessage(), 0, 1000), 'failed');
            } catch (Throwable $releaseError) {
                Log::error('creative.billing.release_failed', [
                    'billing_record_id' => $record->id,
                    'run_id' => $run->id,
                    'item_id' => $item->id,
                    'error' => mb_substr($releaseError->getMessage(), 0, 500),
                ]);
            }
            throw $e;
        }
    }

    /**
     * @return array{artifact_type:string,file:string,billed_points:int}
     */
    protected function generateVoice(CreativeItem $item, CreativeRun $run): array
    {
        $params = $run->params ?: [];
        [$connection, $model] = $this->resolveMediaTarget(
            ApiConnection::TYPE_TTS,
            isset($params['tts_model']) ? (string) $params['tts_model'] : null,
            $run->tenant_id,
        );
        $media = $this->media->using($connection);
        if (! $media->configured()) {
            throw new RuntimeException('未配置可用的语音模型连接或 API Key');
        }
        $spec = $item->spec ?: [];
        $text = trim((string) ($spec['script'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('这段配音缺少台词');
        }
        $voiceId = $media->resolveVoiceId($this->resolveVoiceId($run, (string) ($spec['speaker'] ?? '')));
        if ($voiceId === null) {
            throw new RuntimeException('没有可用的语音音色');
        }
        $voiceName = $media->voiceName($voiceId);
        $format = 'mp3';
        $user = User::findOrFail($run->user_id);
        $record = $this->billing->holdMediaUsage(
            $user,
            $model,
            'tts',
            $this->billing->estimateSpeechSeconds($text, 1.0),
            'creative_item:'.$item->id.':voice:'.Str::uuid(),
            'creative_voice',
            [
                'provider' => $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
                'api_connection_id' => $connection?->id,
                'chat_session_id' => $run->chat_session_id,
                'chat_message_id' => $run->chat_message_id,
            ],
        );
        $file = null;
        try {
            $result = $media->generateSpeech($text, $voiceId, $model, 1.0, 1.0, 0, $format);
            $bytes = (string) ($result['bytes'] ?? '');
            if ($bytes === '') {
                throw new RuntimeException('语音接口没有返回音频');
            }
            File::ensureDirectoryExists($media->voicesDir());
            $file = Str::uuid()->toString().'.'.$format;
            $written = file_put_contents($media->voicesDir().DIRECTORY_SEPARATOR.$file, $bytes);
            if ($written === false) {
                $file = null;
                throw new RuntimeException('音频文件写入失败，请稍后重试');
            }
            $this->assertNotCancelled($run, $item);
            $settled = $this->billing->settleMedia(
                $record->id,
                $this->billing->speechSeconds($result['duration_ms'] ?? null, $text, 1.0),
            );
            $item->update([
                'spec' => array_merge($spec, [
                    'voice_id' => $voiceId,
                    'voice_name' => $voiceName,
                    'model' => $model,
                    'duration_ms' => $result['duration_ms'] ?? null,
                ]),
            ]);

            return [
                'artifact_type' => 'audio',
                'file' => $file,
                'billed_points' => (int) $settled->rounded_points,
            ];
        } catch (Throwable $e) {
            if ($file !== null) {
                $this->runs->deleteArtifactFile('audio', $file);
            }
            try {
                $this->billing->release($record->id, mb_substr($e->getMessage(), 0, 1000), 'failed');
            } catch (Throwable $releaseError) {
                Log::error('creative.billing.release_failed', [
                    'billing_record_id' => $record->id,
                    'run_id' => $run->id,
                    'item_id' => $item->id,
                    'error' => mb_substr($releaseError->getMessage(), 0, 500),
                ]);
            }
            throw $e;
        }
    }

    /**
     * 上游调用期间任务可能已被取消；结算前检查，避免对已取消任务扣费。
     */
    protected function assertNotCancelled(CreativeRun $run, CreativeItem $item): void
    {
        $runStatus = CreativeRun::query()->whereKey($run->id)->value('status');
        $itemStatus = CreativeItem::query()->whereKey($item->id)->value('status');
        if ($runStatus === CreativeRunService::STATUS_CANCELLED
            || $itemStatus === CreativeRunService::STATUS_CANCELLED) {
            throw new RuntimeException('任务已取消');
        }
    }

    protected function resolveVoiceId(CreativeRun $run, string $speaker): string
    {
        $session = $run->session;
        $binding = CharacterVoiceBinding::query()
            ->where('user_id', $run->user_id)
            ->where('character_id', $session?->character_id)
            ->first();
        $valid = array_column(MiniMaxMediaService::VOICES, 'id');
        $characterName = trim((string) ($session?->character?->name ?? ''));
        $isPrimary = $speaker !== '' && ($characterName === '' || mb_strtolower(trim($speaker)) === mb_strtolower($characterName));
        if ($binding) {
            $candidate = $isPrimary ? $binding->voice_id : ($binding->narrator_voice_id ?: $binding->voice_id);
            if (in_array($candidate, $valid, true)) {
                return $candidate;
            }
        }

        // 没有绑定时，用名字稳定选一个默认音色；旁白使用列表最后一个，避免和主角完全同声。
        if (! $isPrimary) {
            return (string) ($valid[count($valid) - 1] ?? 'female-shaonv');
        }
        $index = $characterName === '' ? 0 : (crc32($characterName) % max(1, count($valid)));

        return (string) ($valid[$index] ?? 'female-shaonv');
    }

    /** @return \Illuminate\Support\Collection<int, ApiConnection> */
    protected function activeConnections(string $type, ?int $tenantId)
    {
        return ApiConnection::query()
            ->with('apiProvider')
            ->where('model_type', $type)
            ->where('status', 'active')
            ->withActiveProvider()
            ->where(function ($query) use ($tenantId): void {
                $query->whereNull('tenant_id');
                if ($tenantId !== null) {
                    $query->orWhere('tenant_id', $tenantId);
                }
            })
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{0: ?ApiConnection, 1: string}
     */
    protected function resolveMediaTarget(string $type, ?string $requestedModel, ?int $tenantId): array
    {
        $connections = $this->activeConnections($type, $tenantId);
        $requested = trim((string) $requestedModel);
        $default = $type === ApiConnection::TYPE_IMAGE
            ? ApiConnection::IMAGE_DEFAULT_MODEL
            : ApiConnection::TTS_DEFAULT_MODEL;

        if ($connections->isEmpty()) {
            $model = $requested !== '' ? $requested : $default;
            if (! in_array($model, MiniMaxMediaService::standardModels($type), true)) {
                throw new RuntimeException($type === ApiConnection::TYPE_IMAGE ? '所选生图模型不可用' : '所选语音模型不可用');
            }

            return [null, $model];
        }

        $connection = MiniMaxMediaService::connectionForModel($connections, $type, $requested);
        if (! $connection) {
            throw new RuntimeException($type === ApiConnection::TYPE_IMAGE ? '所选生图模型不可用' : '所选语音模型不可用');
        }
        $model = $requested !== ''
            ? $requested
            : (string) ($connection->default_model ?: $default);

        return [$connection, $model];
    }
}
