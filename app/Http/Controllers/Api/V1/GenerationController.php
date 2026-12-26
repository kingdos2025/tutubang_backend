<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BillingException;
use App\Models\ApiConnection;
use App\Models\ImageGeneration;
use App\Models\VoiceGeneration;
use App\Services\BillingService;
use App\Services\MiniMaxMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * AI 绘图 + 语音合成（多模态生成）。
 * 数据表：image_generations / voice_generations；文件落 storage/app/generations/{images,voices}，
 * 通过公开只读路由 /api/v1/media/{images|voices}/{file} 访问（随机 UUID 文件名）。
 */
class GenerationController extends ApiController
{
    public function __construct(protected MiniMaxMediaService $media, protected BillingService $billing) {}

    /** GET /media/options —— 供前端展示可选模型 / 比例 / 音色 */
    public function options(): JsonResponse
    {
        $imageConnection = $this->activeConnection(ApiConnection::TYPE_IMAGE);
        $ttsConnection = $this->activeConnection(ApiConnection::TYPE_TTS);
        $imageConfigured = $this->media->using($imageConnection)->configured();
        $ttsConfigured = $this->media->using($ttsConnection)->configured();

        return $this->success([
            'configured' => $imageConfigured || $ttsConfigured,
            'image_configured' => $imageConfigured,
            'tts_configured' => $ttsConfigured,
            'image_models' => $this->mediaModels(MiniMaxMediaService::IMAGE_MODELS, $imageConnection),
            'aspect_ratios' => MiniMaxMediaService::ASPECT_RATIOS,
            'tts_models' => $this->mediaModels(MiniMaxMediaService::TTS_MODELS, $ttsConnection),
            'voices' => MiniMaxMediaService::VOICES,
            'formats' => ['mp3', 'wav', 'flac'],
        ]);
    }

    /** 取当前用户可用的、已启用的模型连接（平台全局或所属租户，优先级数值越小越优先） */
    protected function activeConnection(string $type): ?ApiConnection
    {
        $tenantId = $this->tenantId();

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
            ->first();
    }

    /**
     * @param  array<int, string>  $models
     * @return array<int, string>
     */
    protected function mediaModels(array $models, ?ApiConnection $connection): array
    {
        return array_values(array_unique(array_filter(array_merge(
            [$connection?->default_model],
            $models,
        ))));
    }

    /* ----------------------------- 图像 ----------------------------- */

    protected function imagePayload(ImageGeneration $g): array
    {
        $files = $g->files ?: [];

        return [
            'id' => $g->id,
            'prompt' => $g->prompt,
            'model' => $g->model,
            'aspect_ratio' => $g->aspect_ratio,
            'n' => (int) $g->n,
            'prompt_optimizer' => (bool) $g->prompt_optimizer,
            'status' => $g->status,
            'files' => $files,
            'urls' => array_map(fn (string $file): string => '/api/v1/media/images/'.$file, $files),
            'error' => $g->error,
            'latency_ms' => $g->latency_ms,
            'created_at' => optional($g->created_at)->toISOString(),
        ];
    }

    public function images(): JsonResponse
    {
        $rows = ImageGeneration::query()
            ->where('user_id', $this->user()->id)
            ->where('status', 'completed')
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        return $this->success($rows->map(fn (ImageGeneration $g) => $this->imagePayload($g))->values());
    }

    public function generateImage(Request $request): JsonResponse
    {
        // MiniMax 生图通常 15–35s，PHP 内置服务器默认 max_execution_time=30s，需要显式放宽
        @set_time_limit(300);

        $connection = $this->activeConnection(ApiConnection::TYPE_IMAGE);
        $media = $this->media->using($connection);
        $models = $this->mediaModels(MiniMaxMediaService::IMAGE_MODELS, $connection);
        $data = $request->validate([
            'prompt' => 'required|string|max:1500',
            'model' => ['nullable', 'string', Rule::in($models)],
            'aspect_ratio' => ['nullable', 'string', Rule::in(MiniMaxMediaService::ASPECT_RATIOS)],
            'n' => 'nullable|integer|min:1|max:4',
            'prompt_optimizer' => 'nullable|boolean',
        ]);

        if (! $media->configured()) {
            return $this->fail(
                $connection
                    ? '当前生图模型连接未配置 API Key，无法生成图片'
                    : '未配置 MINIMAX_API_KEY，无法生成图片',
                503,
            );
        }

        $record = ImageGeneration::create([
            'tenant_id' => $this->tenantId(),
            'user_id' => $this->user()->id,
            'prompt' => trim($data['prompt']),
            'model' => $data['model'] ?? ($connection?->default_model ?: ApiConnection::IMAGE_DEFAULT_MODEL),
            'aspect_ratio' => $data['aspect_ratio'] ?? '1:1',
            'n' => (int) ($data['n'] ?? 1),
            'prompt_optimizer' => array_key_exists('prompt_optimizer', $data) ? (bool) $data['prompt_optimizer'] : true,
            'status' => 'pending',
        ]);

        $billingRecord = null;
        try {
            $billingRecord = $this->billing->holdMediaUsage(
                $this->user(),
                (string) $record->model,
                'image',
                (int) $record->n,
                'image_generation:'.$record->id,
                'image',
                [
                    'provider' => $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
                    'api_connection_id' => $connection?->id,
                    'image_generation_id' => $record->id,
                ],
            );
            $result = $media->generateImages(
                $record->prompt,
                $record->model,
                $record->aspect_ratio,
                $record->n,
                (bool) $record->prompt_optimizer,
            );
            $record->update([
                'status' => 'completed',
                'files' => $result['files'],
                'latency_ms' => $result['latency_ms'],
            ]);
            $this->billing->settleMedia($billingRecord->id, max(1, count($result['files'] ?? [])));

            return $this->success($this->imagePayload($record->fresh()), '图片已生成', 201);
        } catch (Throwable $e) {
            if ($billingRecord) {
                try {
                    $this->billing->release($billingRecord->id, $e->getMessage(), 'failed');
                } catch (Throwable $ignored) {
                }
            }
            $message = mb_substr($e->getMessage(), 0, 1000);
            $record->update(['status' => 'failed', 'error' => $message]);

            return $this->fail($message, $e instanceof BillingException ? $e->status : 502);
        }
    }

    /* ----------------------------- 语音 ----------------------------- */

    protected function voicePayload(VoiceGeneration $g): array
    {
        return [
            'id' => $g->id,
            'text' => $g->text,
            'model' => $g->model,
            'voice_id' => $g->voice_id,
            'voice_name' => $g->voice_name,
            'speed' => (float) $g->speed,
            'volume' => (float) $g->volume,
            'pitch' => (int) $g->pitch,
            'format' => $g->format,
            'status' => $g->status,
            'file' => $g->file_path,
            'url' => $g->file_path ? '/api/v1/media/voices/'.$g->file_path : null,
            'file_size' => $g->file_size,
            'duration_ms' => $g->duration_ms,
            'error' => $g->error,
            'latency_ms' => $g->latency_ms,
            'created_at' => optional($g->created_at)->toISOString(),
        ];
    }

    public function voices(): JsonResponse
    {
        $rows = VoiceGeneration::query()
            ->where('user_id', $this->user()->id)
            ->where('status', 'completed')
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        return $this->success($rows->map(fn (VoiceGeneration $g) => $this->voicePayload($g))->values());
    }

    public function generateVoice(Request $request): JsonResponse
    {
        @set_time_limit(180);

        $connection = $this->activeConnection(ApiConnection::TYPE_TTS);
        $media = $this->media->using($connection);
        $voiceIds = array_column(MiniMaxMediaService::VOICES, 'id');
        $models = $this->mediaModels(MiniMaxMediaService::TTS_MODELS, $connection);
        $data = $request->validate([
            'text' => 'required|string|max:2000',
            'voice_id' => ['nullable', 'string', Rule::in($voiceIds)],
            'model' => ['nullable', 'string', Rule::in($models)],
            'speed' => 'nullable|numeric|min:0.5|max:2',
            'volume' => 'nullable|numeric|min:0.1|max:10',
            'pitch' => 'nullable|integer|min:-12|max:12',
            'format' => ['nullable', 'string', Rule::in(['mp3', 'wav', 'flac'])],
        ]);

        if (! $media->configured()) {
            return $this->fail(
                $connection
                    ? '当前 TTS 模型连接未配置 API Key，无法生成语音'
                    : '未配置 MINIMAX_API_KEY，无法生成语音',
                503,
            );
        }

        $text = trim($data['text']);
        $voiceId = $data['voice_id'] ?? MiniMaxMediaService::VOICES[0]['id'];
        $voiceName = collect(MiniMaxMediaService::VOICES)->firstWhere('id', $voiceId)['name'] ?? $voiceId;
        $format = $data['format'] ?? 'mp3';

        $record = VoiceGeneration::create([
            'tenant_id' => $this->tenantId(),
            'user_id' => $this->user()->id,
            'text' => $text,
            'model' => $data['model'] ?? ($connection?->default_model ?: ApiConnection::TTS_DEFAULT_MODEL),
            'voice_id' => $voiceId,
            'voice_name' => $voiceName,
            'speed' => isset($data['speed']) ? (float) $data['speed'] : 1.0,
            'volume' => isset($data['volume']) ? (float) $data['volume'] : 1.0,
            'pitch' => isset($data['pitch']) ? (int) $data['pitch'] : 0,
            'format' => $format,
            'status' => 'pending',
        ]);

        $billingRecord = null;
        try {
            $billingRecord = $this->billing->holdMediaUsage(
                $this->user(),
                (string) $record->model,
                'tts',
                $this->billing->estimateSpeechSeconds((string) $record->text, (float) $record->speed),
                'voice_generation:'.$record->id,
                'voice',
                [
                    'provider' => $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
                    'api_connection_id' => $connection?->id,
                    'voice_generation_id' => $record->id,
                ],
            );
            $result = $media->generateSpeech(
                $record->text,
                $record->voice_id,
                $record->model,
                (float) $record->speed,
                (float) $record->volume,
                (int) $record->pitch,
                $format,
            );
            File::ensureDirectoryExists($media->voicesDir());
            $file = Str::uuid()->toString().'.'.$format;
            file_put_contents($media->voicesDir().DIRECTORY_SEPARATOR.$file, $result['bytes']);

            $record->update([
                'status' => 'completed',
                'file_path' => $file,
                'file_size' => strlen($result['bytes']),
                'duration_ms' => $result['duration_ms'],
                'latency_ms' => $result['latency_ms'],
            ]);
            $this->billing->settleMedia(
                $billingRecord->id,
                $this->billing->speechSeconds($result['duration_ms'] ?? null, (string) $record->text, (float) $record->speed),
            );

            return $this->success($this->voicePayload($record->fresh()), '语音已生成', 201);
        } catch (Throwable $e) {
            if ($billingRecord) {
                try {
                    $this->billing->release($billingRecord->id, $e->getMessage(), 'failed');
                } catch (Throwable $ignored) {
                }
            }
            $message = mb_substr($e->getMessage(), 0, 1000);
            $record->update(['status' => 'failed', 'error' => $message]);

            return $this->fail($message, $e instanceof BillingException ? $e->status : 502);
        }
    }

    /* ----------------------------- 媒体文件（公开只读） ----------------------------- */

    public function imageFile(string $file): BinaryFileResponse|JsonResponse
    {
        return $this->serveMedia($this->media->imagesDir(), $file, [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        ]);
    }

    public function voiceFile(string $file): BinaryFileResponse|JsonResponse
    {
        return $this->serveMedia($this->media->voicesDir(), $file, [
            'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'flac' => 'audio/flac',
        ]);
    }

    /**
     * @param  array<string, string>  $mimes
     */
    protected function serveMedia(string $dir, string $file, array $mimes): BinaryFileResponse|JsonResponse
    {
        // 只允许「UUID.ext」形式，杜绝路径穿越
        if (! preg_match('/^[a-f0-9-]{36}\.([a-z0-9]{2,5})$/i', $file, $m)) {
            return $this->fail('文件不存在', 404);
        }
        $ext = strtolower($m[1]);
        $path = $dir.DIRECTORY_SEPARATOR.$file;
        if (! isset($mimes[$ext]) || ! is_file($path)) {
            return $this->fail('文件不存在', 404);
        }

        return response()->file($path, [
            'Content-Type' => $mimes[$ext],
            'Cache-Control' => 'public, max-age=86400',
            'Content-Disposition' => 'inline; filename="'.$file.'"',
        ]);
    }
}
