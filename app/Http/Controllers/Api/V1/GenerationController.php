<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ImageGeneration;
use App\Models\VoiceGeneration;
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
    public function __construct(protected MiniMaxMediaService $media) {}

    /** GET /media/options —— 供前端展示可选模型 / 比例 / 音色 */
    public function options(): JsonResponse
    {
        return $this->success([
            'configured' => $this->media->configured(),
            'image_models' => MiniMaxMediaService::IMAGE_MODELS,
            'aspect_ratios' => MiniMaxMediaService::ASPECT_RATIOS,
            'tts_models' => MiniMaxMediaService::TTS_MODELS,
            'voices' => MiniMaxMediaService::VOICES,
            'formats' => ['mp3', 'wav', 'flac'],
        ]);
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

        $data = $request->validate([
            'prompt' => 'required|string|max:1500',
            'model' => ['nullable', 'string', Rule::in(MiniMaxMediaService::IMAGE_MODELS)],
            'aspect_ratio' => ['nullable', 'string', Rule::in(MiniMaxMediaService::ASPECT_RATIOS)],
            'n' => 'nullable|integer|min:1|max:4',
            'prompt_optimizer' => 'nullable|boolean',
        ]);

        if (! $this->media->configured()) {
            return $this->fail('未配置 MINIMAX_API_KEY，无法生成图片', 503);
        }

        $record = ImageGeneration::create([
            'tenant_id' => $this->tenantId(),
            'user_id' => $this->user()->id,
            'prompt' => trim($data['prompt']),
            'model' => $data['model'] ?? 'image-01',
            'aspect_ratio' => $data['aspect_ratio'] ?? '1:1',
            'n' => (int) ($data['n'] ?? 1),
            'prompt_optimizer' => array_key_exists('prompt_optimizer', $data) ? (bool) $data['prompt_optimizer'] : true,
            'status' => 'pending',
        ]);

        try {
            $result = $this->media->generateImages(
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

            return $this->success($this->imagePayload($record->fresh()), '图片已生成', 201);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 1000);
            $record->update(['status' => 'failed', 'error' => $message]);

            return $this->fail($message, 502);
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

        $voiceIds = array_column(MiniMaxMediaService::VOICES, 'id');
        $data = $request->validate([
            'text' => 'required|string|max:2000',
            'voice_id' => ['nullable', 'string', Rule::in($voiceIds)],
            'model' => ['nullable', 'string', Rule::in(MiniMaxMediaService::TTS_MODELS)],
            'speed' => 'nullable|numeric|min:0.5|max:2',
            'volume' => 'nullable|numeric|min:0.1|max:10',
            'pitch' => 'nullable|integer|min:-12|max:12',
            'format' => ['nullable', 'string', Rule::in(['mp3', 'wav', 'flac'])],
        ]);

        if (! $this->media->configured()) {
            return $this->fail('未配置 MINIMAX_API_KEY，无法生成语音', 503);
        }

        $text = trim($data['text']);
        $voiceId = $data['voice_id'] ?? MiniMaxMediaService::VOICES[0]['id'];
        $voiceName = collect(MiniMaxMediaService::VOICES)->firstWhere('id', $voiceId)['name'] ?? $voiceId;
        $format = $data['format'] ?? 'mp3';

        $record = VoiceGeneration::create([
            'tenant_id' => $this->tenantId(),
            'user_id' => $this->user()->id,
            'text' => $text,
            'model' => $data['model'] ?? 'speech-2.8-hd',
            'voice_id' => $voiceId,
            'voice_name' => $voiceName,
            'speed' => isset($data['speed']) ? (float) $data['speed'] : 1.0,
            'volume' => isset($data['volume']) ? (float) $data['volume'] : 1.0,
            'pitch' => isset($data['pitch']) ? (int) $data['pitch'] : 0,
            'format' => $format,
            'status' => 'pending',
        ]);

        try {
            $result = $this->media->generateSpeech(
                $record->text,
                $record->voice_id,
                $record->model,
                (float) $record->speed,
                (float) $record->volume,
                (int) $record->pitch,
                $format,
            );
            File::ensureDirectoryExists($this->media->voicesDir());
            $file = Str::uuid()->toString().'.'.$format;
            file_put_contents($this->media->voicesDir().DIRECTORY_SEPARATOR.$file, $result['bytes']);

            $record->update([
                'status' => 'completed',
                'file_path' => $file,
                'file_size' => strlen($result['bytes']),
                'duration_ms' => $result['duration_ms'],
                'latency_ms' => $result['latency_ms'],
            ]);

            return $this->success($this->voicePayload($record->fresh()), '语音已生成', 201);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 1000);
            $record->update(['status' => 'failed', 'error' => $message]);

            return $this->fail($message, 502);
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
