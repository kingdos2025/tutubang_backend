<?php

namespace App\Services;

use App\Models\ApiConnection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * MiniMax 多模态生成（从 SillyTavern 迁移的能力）：
 *  - 图像生成：POST {mediaBase}/v1/image_generation   model: image-01 / image-01-live
 *  - 语音合成：POST {mediaBase}/v1/t2a_v2              model: speech-2.8-hd 等，返回 hex 音频
 *
 * 说明：MiniMax-M4 是文本对话模型，实测 image_generation 传 MiniMax-M4 会返回 2013 unsupported model；
 * 生图使用 MiniMax 的图像模型 image-01（与 SillyTavern 中已跑通的配置一致）。
 * API Key 只从服务端配置读取（.env 的 MINIMAX_API_KEY），绝不下发到前端。
 */
class MiniMaxMediaService
{
    public const IMAGE_MODELS = ['image-01', 'image-01-live'];

    public const ASPECT_RATIOS = ['1:1', '16:9', '4:3', '3:2', '2:3', '3:4', '9:16', '21:9'];

    public const TTS_MODELS = [
        'speech-2.8-hd', 'speech-2.8-turbo',
        'speech-2.6-hd', 'speech-2.6-turbo',
        'speech-02-hd', 'speech-02-turbo',
    ];

    /** 音色（SillyTavern 中实测可用的 voice_id） */
    public const VOICES = [
        ['id' => 'female-shaonv', 'name' => '少女音', 'lang' => 'zh-CN'],
        ['id' => 'male-qn-qingse', 'name' => '青涩青年', 'lang' => 'zh-CN'],
        ['id' => 'Chinese (Mandarin)_Unrestrained_Young_Man', 'name' => '不羁青年', 'lang' => 'zh-CN'],
        ['id' => 'English_Trustworthy_Man', 'name' => '英文男声', 'lang' => 'en'],
    ];

    /** 生图 / TTS 管理台中已启用的连接；为空时回退 .env 的 MINIMAX_API_KEY / MINIMAX_MEDIA_BASE_URL */
    protected ?ApiConnection $connection = null;

    /** 绑定本次调用使用的模型连接（克隆实例，避免跨请求污染） */
    public function using(?ApiConnection $connection): static
    {
        $instance = clone $this;
        $instance->connection = $connection;

        return $instance;
    }

    public function configured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function apiKey(): string
    {
        if ($this->connection) {
            $key = trim((string) $this->connection->api_key_encrypted);
            if ($key !== '') {
                return $key;
            }
        }

        return trim((string) config('services.minimax.api_key', ''));
    }

    /** 图像 / 语音使用国内站域名（默认 api.minimaxi.com，证书链完整）；可用 MINIMAX_MEDIA_BASE_URL 覆盖 */
    public function mediaBaseUrl(): string
    {
        if ($this->connection && filled($this->connection->base_url)) {
            // 管理台允许填 MiniMax 根地址或误填带 /v1 的对话地址，这里统一归一为根地址。
            return rtrim((string) preg_replace('#/v1$#i', '', rtrim((string) $this->connection->base_url, '/')), '/');
        }

        return rtrim((string) config('services.minimax.media_base_url', 'https://api.minimaxi.com'), '/');
    }

    public function imagesDir(): string
    {
        return storage_path('app/generations/images');
    }

    public function voicesDir(): string
    {
        return storage_path('app/generations/voices');
    }

    /**
     * 本机 PHP cURL 未配置系统 CA 时（curl.cainfo 为空）HTTPS 会报 SSL error 60，
     * 这里显式使用项目内的 CA 证书包（storage/certs/cacert.pem，可从 curl.se/ca/cacert.pem 更新）。
     */
    public static function caBundle(): ?string
    {
        $candidates = array_filter([
            env('MINIMAX_CA_BUNDLE'),
            storage_path('certs/cacert.pem'),
        ]);
        foreach ($candidates as $path) {
            if (is_string($path) && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * 生成图片并下载到本地存储。
     *
     * @return array{files: string[], latency_ms: int}
     */
    public function generateImages(string $prompt, string $model, string $aspect, int $count, bool $optimizer): array
    {
        $started = microtime(true);

        $json = $this->postJson('/v1/image_generation', [
            'model' => $model,
            'prompt' => $prompt,
            'aspect_ratio' => $aspect,
            'response_format' => 'url',
            'n' => $count,
            'prompt_optimizer' => $optimizer,
        ], 180);

        $urls = $json['data']['image_urls'] ?? [];
        if (! is_array($urls) || $urls === []) {
            throw new RuntimeException('图像接口没有返回图片');
        }

        File::ensureDirectoryExists($this->imagesDir());
        $files = [];

        foreach ($urls as $url) {
            $downloadRequest = Http::timeout(120);
            if ($ca = self::caBundle()) {
                $downloadRequest = $downloadRequest->withOptions(['verify' => $ca]);
            }
            $download = $downloadRequest->get($url);
            if (! $download->successful()) {
                throw new RuntimeException('图片下载失败（HTTP '.$download->status().'）');
            }
            $bytes = $download->body();
            if ($bytes === '' || strlen($bytes) < 128) {
                throw new RuntimeException('图片下载内容为空');
            }
            $mime = strtolower((string) $download->header('Content-Type'));
            $ext = match (true) {
                str_contains($mime, 'png') => 'png',
                str_contains($mime, 'webp') => 'webp',
                default => 'jpg',
            };
            $file = Str::uuid()->toString().'.'.$ext;
            file_put_contents($this->imagesDir().DIRECTORY_SEPARATOR.$file, $bytes);
            $files[] = $file;
        }

        return ['files' => $files, 'latency_ms' => (int) round((microtime(true) - $started) * 1000)];
    }

    /**
     * 语音合成：返回音频二进制。
     *
     * @return array{bytes: string, duration_ms: int|null, latency_ms: int}
     */
    public function generateSpeech(
        string $text,
        string $voiceId,
        string $model,
        float $speed,
        float $volume,
        int $pitch,
        string $format,
    ): array {
        $started = microtime(true);

        $json = $this->postJson('/v1/t2a_v2', [
            'model' => $model,
            'text' => $text,
            'stream' => false,
            'voice_setting' => [
                'voice_id' => $voiceId,
                'speed' => $speed,
                'vol' => $volume,
                'pitch' => $pitch,
            ],
            'audio_setting' => [
                'sample_rate' => 32000,
                'bitrate' => 128000,
                'format' => $format,
                'channel' => 1,
            ],
        ], 120, ['MM-API-Source' => 'XiangcaoAI']);

        $hex = $json['data']['audio'] ?? '';
        if (! is_string($hex) || $hex === '') {
            throw new RuntimeException('语音接口没有返回音频');
        }
        $clean = preg_replace('/^0x/i', '', preg_replace('/\s+/', '', $hex));
        $bytes = @hex2bin($clean);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('语音数据解码失败');
        }

        $info = $json['extra_info'] ?? ($json['data']['extra_info'] ?? []);
        $duration = isset($info['audio_length']) ? (int) $info['audio_length'] : null;

        return [
            'bytes' => $bytes,
            'duration_ms' => $duration,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * 统一 POST：校验 HTTP 状态与 MiniMax base_resp.status_code。
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $extraHeaders
     * @return array<string, mixed>
     */
    protected function postJson(string $path, array $body, int $timeout, array $extraHeaders = []): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('未配置 MINIMAX_API_KEY，无法调用 MiniMax 多模态接口');
        }

        try {
            $request = Http::withToken($this->apiKey())
                ->acceptJson()
                ->timeout($timeout)
                ->withHeaders($extraHeaders);
            if ($ca = self::caBundle()) {
                $request = $request->withOptions(['verify' => $ca]);
            }
            $response = $request->post($this->mediaBaseUrl().$path, $body);
        } catch (\Throwable $e) {
            throw new RuntimeException('无法连接 MiniMax 接口：'.substr($e->getMessage(), 0, 200));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('MiniMax 接口返回异常（HTTP '.$response->status().'）');
        }

        $code = $json['base_resp']['status_code'] ?? null;
        if (! $response->successful() || ($code !== null && (int) $code !== 0)) {
            throw new RuntimeException($this->errorMessage($json, $response->status()));
        }
        if (isset($json['base_resp']) && $code === null) {
            // 没有 status_code 时按失败处理，避免静默成功
            throw new RuntimeException('MiniMax 接口返回未知结构');
        }
        if (! isset($json['base_resp']) && (isset($json['error']) || isset($json['message']))) {
            throw new RuntimeException($this->errorMessage($json, $response->status()));
        }

        return $json;
    }

    protected function errorMessage(array $json, int $status): string
    {
        $code = $json['base_resp']['status_code'] ?? null;
        $msg = (string) ($json['base_resp']['status_msg']
            ?? ($json['error']['message'] ?? ($json['message'] ?? 'MiniMax 接口错误')));

        if ((int) $code === 1004) {
            return 'MiniMax 鉴权失败：请检查 MINIMAX_API_KEY 与 MINIMAX_MEDIA_BASE_URL';
        }
        if ((int) $code === 2013) {
            return 'MiniMax 参数错误：'.$msg;
        }
        if ((int) $code === 1008 || stripos($msg, 'balance') !== false || stripos($msg, '余额') !== false) {
            return 'MiniMax 账户余额不足：'.$msg;
        }

        return 'MiniMax 错误'.($code ? "（{$code}）" : "（HTTP {$status}）").'：'.$msg;
    }
}
