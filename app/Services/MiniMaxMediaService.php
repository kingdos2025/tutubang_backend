<?php

namespace App\Services;

use App\Models\ApiConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * 多模态生成适配器（类名沿用历史命名）：
 *  - MiniMax：图像 /v1/image_generation，语音 /v1/t2a_v2
 *  - RBQ：图像 /ai/generate-image（NovelAI 中转协议，ZIP 返回 PNG），
 *          语音 /v1/audio/speech（OpenAI TTS 兼容协议）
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

    /** RBQ 语音接口在没有传 voice / 旧前端仍传 MiniMax 音色时使用的官方默认音色。 */
    public const RBQ_DEFAULT_VOICE = 'default';

    /**
     * 平台统一的画幅枚举 -> NovelAI 可接受的宽高（均为 64 的倍数，约 0.6–1MP）。
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const RBQ_IMAGE_DIMENSIONS = [
        '1:1' => [1024, 1024],
        '16:9' => [1344, 768],
        '4:3' => [1024, 768],
        '3:2' => [1152, 768],
        '2:3' => [768, 1152],
        '3:4' => [768, 1024],
        '9:16' => [576, 1024],
        '21:9' => [1344, 576],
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

    /** 当前连接对应的服务商驱动（兼容旧数据时为空）。 */
    public function provider(): string
    {
        return (string) ($this->connection?->provider ?? '');
    }

    public function isRbq(): bool
    {
        return $this->provider() === ApiConnection::PROVIDER_RBQ;
    }

    public function apiKey(): string
    {
        if ($this->connection) {
            $key = trim((string) $this->connection->api_key_encrypted);
            if ($key !== '') {
                return $key;
            }
            // 非 MiniMax 连接不能误用 .env 里的 MINIMAX_API_KEY 兜底。
            if ($this->provider() !== '' && $this->provider() !== ApiConnection::PROVIDER_MINIMAX) {
                return '';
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
     * 某模型类型当前所有可售模型：来自全部已启用连接。
     * MiniMax 连接保留原有内置模型清单；其他驱动只公布该连接在后台登记的 default_model，
     * 避免把服务商目录里未定价、未启用的模型也暴露给用户。
     *
     * @param  iterable<int, ApiConnection>  $connections
     * @return array<int, string>
     */
    public static function modelsFromConnections(string $type, iterable $connections): array
    {
        $models = [];
        $hasConnection = false;

        foreach ($connections as $connection) {
            $hasConnection = true;
            $default = trim((string) ($connection->default_model ?? ''));
            if ($default !== '') {
                $models[] = $default;
            }
            if ($connection->provider === ApiConnection::PROVIDER_MINIMAX) {
                foreach (self::standardModels($type) as $model) {
                    $models[] = $model;
                }
            }
        }

        // 没有任何后台连接时保留旧的 .env MiniMax 兜底路径。
        if (! $hasConnection) {
            return self::standardModels($type);
        }

        return array_values(array_unique(array_filter($models)));
    }

    /**
     * 根据用户选择的模型找到应使用的连接。
     * 优先精确匹配 default_model；MiniMax 仍允许使用其内置模型清单。
     *
     * @param  iterable<int, ApiConnection>  $connections
     */
    public static function connectionForModel(iterable $connections, string $type, ?string $model): ?ApiConnection
    {
        $model = trim((string) $model);
        $first = null;
        $minimax = null;

        foreach ($connections as $connection) {
            $first ??= $connection;
            if ($connection->provider === ApiConnection::PROVIDER_MINIMAX) {
                $minimax ??= $connection;
            }
            if ($model !== '' && trim((string) $connection->default_model) === $model) {
                return $connection;
            }
        }

        if ($model === '') {
            return $first;
        }
        if ($minimax && in_array($model, self::standardModels($type), true)) {
            return $minimax;
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function standardModels(string $type): array
    {
        return $type === ApiConnection::TYPE_IMAGE ? self::IMAGE_MODELS : self::TTS_MODELS;
    }

    /**
     * 生成图片并下载到本地存储。
     *
     * @return array{files: string[], latency_ms: int}
     */
    public function generateImages(string $prompt, string $model, string $aspect, int $count, bool $optimizer): array
    {
        if ($this->isRbq()) {
            return $this->generateRbqImages($prompt, $model, $aspect, $count);
        }

        $started = microtime(true);

        // 生图请求 + 下载总耗时必须小于队列 Job timeout（110s）与 worker --timeout=120，
        // 否则 Job 会被强杀，catch 不执行，计费 hold 无法释放、item 卡在 running。
        $json = $this->postJson('/v1/image_generation', [
            'model' => $model,
            'prompt' => $prompt,
            'aspect_ratio' => $aspect,
            'response_format' => 'url',
            'n' => $count,
            'prompt_optimizer' => $optimizer,
        ], 75);

        $urls = $json['data']['image_urls'] ?? [];
        if (! is_array($urls) || $urls === []) {
            throw new RuntimeException('图像接口没有返回图片');
        }

        File::ensureDirectoryExists($this->imagesDir());
        $files = [];

        foreach ($urls as $url) {
            $downloadRequest = Http::timeout(20);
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
            if (file_put_contents($this->imagesDir().DIRECTORY_SEPARATOR.$file, $bytes) === false) {
                throw new RuntimeException('图片文件写入失败');
            }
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
        if ($this->isRbq()) {
            return $this->generateRbqSpeech($text, $voiceId, $model, $speed, $format);
        }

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
        ], 75, ['MM-API-Source' => 'Yaocao88']);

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

    /* ------------------------------- RBQ -------------------------------- */

    /**
     * RBQ 图像中转：完全兼容 NovelAI /ai/generate-image，成功时返回 ZIP（内含 PNG）。
     *
     * @return array{files: string[], latency_ms: int}
     */
    protected function generateRbqImages(string $prompt, string $model, string $aspect, int $count): array
    {
        $started = microtime(true);
        $base = $this->rbqBaseUrl();
        [$positive, $negative] = $this->splitNegativePrompt($prompt);
        [$width, $height] = self::RBQ_IMAGE_DIMENSIONS[$aspect] ?? self::RBQ_IMAGE_DIMENSIONS['1:1'];

        $body = [
            'input' => $positive,
            'model' => $model !== '' ? $model : 'nai-diffusion-5-full',
            'action' => 'generate',
            'parameters' => [
                'params_version' => 4,
                'width' => $width,
                'height' => $height,
                'steps' => 23,
                'scale' => 7.0,
                'sampler' => 'k_euler_ancestral',
                'noise_schedule' => 'karras',
                'seed' => random_int(0, 4294967295),
                'n_samples' => max(1, min(4, $count)),
                'negative_prompt' => $negative,
            ],
        ];

        try {
            // 生图请求必须小于 Job timeout（110s），否则 SIGALRM 强杀时 catch 不执行、
            // 计费 hold 无法释放；RBQ 生图直连通常数秒~数十秒，75s 上界足够且留足缓冲。
            $request = Http::withToken($this->apiKey())
                ->timeout(75);
            if ($ca = self::caBundle()) {
                $request = $request->withOptions(['verify' => $ca]);
            }
            $response = $request->post($base.'/ai/generate-image', $body);
        } catch (Throwable $e) {
            throw new RuntimeException('无法连接 RBQ 生图接口：'.substr($e->getMessage(), 0, 200));
        }

        if (! $response->successful()) {
            throw $this->rbqError($response);
        }

        $contentType = strtolower((string) $response->header('Content-Type'));
        $bytes = $response->body();
        $images = $this->extractRbqImages($bytes, $contentType);
        if ($images === []) {
            $json = json_decode($bytes, true);
            if (is_array($json) && (isset($json['error']) || isset($json['message']) || isset($json['detail']))) {
                throw new RuntimeException('RBQ 生图接口错误：'.$this->rbqMessageFromJson($json));
            }
            throw new RuntimeException('图像接口没有返回图片');
        }

        File::ensureDirectoryExists($this->imagesDir());
        $files = [];
        foreach (array_slice($images, 0, max(1, min(4, $count))) as $imageBytes) {
            if ($imageBytes === '' || strlen($imageBytes) < 128) {
                continue;
            }
            $file = Str::uuid()->toString().'.'.$this->imageExtension($imageBytes);
            file_put_contents($this->imagesDir().DIRECTORY_SEPARATOR.$file, $imageBytes);
            $files[] = $file;
        }
        if ($files === []) {
            throw new RuntimeException('图像接口没有返回图片');
        }

        return ['files' => $files, 'latency_ms' => (int) round((microtime(true) - $started) * 1000)];
    }

    /**
     * RBQ 语音中转：OpenAI 兼容的 /v1/audio/speech，直接返回音频二进制。
     *
     * @return array{bytes: string, duration_ms: int|null, latency_ms: int}
     */
    protected function generateRbqSpeech(string $text, string $voiceId, string $model, float $speed, string $format): array
    {
        $started = microtime(true);
        $base = $this->rbqBaseUrl();

        $body = [
            'model' => $model !== '' ? $model : 'tts-1',
            'input' => $text,
            'voice' => $voiceId !== '' ? $voiceId : self::RBQ_DEFAULT_VOICE,
            'response_format' => $format,
            'speed' => $speed,
        ];

        try {
            // 同生图：小于 Job timeout（110s），保证超时走 catch 释放计费 hold。
            $request = Http::withToken($this->apiKey())
                ->timeout(75);
            if ($ca = self::caBundle()) {
                $request = $request->withOptions(['verify' => $ca]);
            }
            $response = $request->post($base.'/v1/audio/speech', $body);
        } catch (Throwable $e) {
            throw new RuntimeException('无法连接 RBQ 语音接口：'.substr($e->getMessage(), 0, 200));
        }

        if (! $response->successful()) {
            throw $this->rbqError($response);
        }

        $bytes = $response->body();
        $contentType = strtolower((string) $response->header('Content-Type'));
        if (str_contains($contentType, 'json') || str_starts_with(ltrim($bytes), '{')) {
            $json = json_decode($bytes, true);
            if (is_array($json)) {
                // 兼容部分 OpenAI 代理返回的 { audio: hex/base64 } 结构。
                $encoded = $json['audio'] ?? ($json['data']['audio'] ?? null);
                if (is_string($encoded) && $encoded !== '') {
                    $clean = preg_replace('/^0x/i', '', preg_replace('/\s+/', '', $encoded));
                    $decoded = ctype_xdigit($clean) && strlen($clean) % 2 === 0
                        ? @hex2bin($clean)
                        : base64_decode($clean, true);
                    if (is_string($decoded) && $decoded !== '') {
                        $bytes = $decoded;
                    }
                }
                if (isset($json['error']) || isset($json['message']) || isset($json['detail'])) {
                    throw new RuntimeException('RBQ 语音接口错误：'.$this->rbqMessageFromJson($json));
                }
                if ($bytes === $response->body()) {
                    throw new RuntimeException('语音接口返回了非音频内容');
                }
            }
        }
        if ($bytes === '' || strlen($bytes) < 128) {
            throw new RuntimeException('语音接口没有返回音频');
        }

        $duration = $response->header('X-Relay-Duration-Ms');
        $duration = is_numeric($duration) ? (int) $duration : null;

        return [
            'bytes' => $bytes,
            'duration_ms' => $duration,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * 当前连接可用的音色列表。
     *
     * @return array<int, array{id: string, name: string, lang?: string}>
     */
    public function voices(): array
    {
        if (! $this->isRbq()) {
            return self::VOICES;
        }

        return $this->rbqVoices();
    }

    /**
     * 把前端传入的音色规范化为当前服务商可用的音色。
     * RBQ 不再接受 MiniMax 内置音色；旧前端或旧偏好传了 MiniMax 音色时回退 RBQ 默认音色。
     */
    public function resolveVoiceId(?string $voiceId): ?string
    {
        $voiceId = trim((string) $voiceId);
        $minimaxIds = array_column(self::VOICES, 'id');

        if ($this->isRbq()) {
            if ($voiceId === '' || in_array($voiceId, $minimaxIds, true)) {
                return self::RBQ_DEFAULT_VOICE;
            }

            return mb_substr($voiceId, 0, 128);
        }

        if ($voiceId === '') {
            return $minimaxIds[0] ?? null;
        }

        return in_array($voiceId, $minimaxIds, true) ? $voiceId : null;
    }

    public function voiceName(string $voiceId): string
    {
        foreach ($this->voices() as $voice) {
            if ((string) ($voice['id'] ?? '') === $voiceId) {
                return (string) ($voice['name'] ?? $voiceId);
            }
        }

        return $voiceId;
    }

    /**
     * RBQ 音色目录。优先读取官方 /v1/audio/voices，失败时至少返回 default 供前端使用。
     *
     * @return array<int, array{id: string, name: string, lang?: string}>
     */
    protected function rbqVoices(): array
    {
        $fallback = [['id' => self::RBQ_DEFAULT_VOICE, 'name' => '默认音色']];
        if ($this->apiKey() === '') {
            return $fallback;
        }

        try {
            $base = $this->rbqBaseUrl();
        } catch (Throwable) {
            return $fallback;
        }

        $cacheKey = 'rbq_voice_catalog:'.sha1($base.'|'.$this->apiKey());
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        try {
            $request = Http::withToken($this->apiKey())
                ->acceptJson()
                ->timeout(8);
            if ($ca = self::caBundle()) {
                $request = $request->withOptions(['verify' => $ca]);
            }
            $response = $request->get($base.'/v1/audio/voices');
            if (! $response->successful()) {
                return $fallback;
            }
            $json = $response->json();
            $rows = is_array($json['voices'] ?? null) ? $json['voices'] : [];
            $voices = [];
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ($row['title'] ?? $id)));
                $voices[] = ['id' => $id, 'name' => $name !== '' ? $name : $id];
            }
            if ($voices === []) {
                return $fallback;
            }

            $defaultId = trim((string) ($json['default_voice'] ?? ''));
            if ($defaultId !== '') {
                usort($voices, fn (array $a, array $b): int => ($a['id'] === $defaultId ? 0 : 1) <=> ($b['id'] === $defaultId ? 0 : 1));
            }
            Cache::put($cacheKey, $voices, now()->addMinutes(10));

            return $voices;
        } catch (Throwable) {
            return $fallback;
        }
    }

    /** RBQ 根地址（允许管理台误填完整的 /ai/generate-image、/v1/audio/speech 等路径）。 */
    protected function rbqBaseUrl(): string
    {
        $base = trim((string) ($this->connection?->base_url ?? ''));
        if ($base === '') {
            throw new RuntimeException('RBQ 服务商未配置 Base URL');
        }

        $base = rtrim($base, '/');
        $base = (string) preg_replace(
            '#/(?:ai/(?:generate-image(?:-stream)?|encode-vibe|augment-image|upscale|quote)|v1(?:/audio/(?:speech|voices|scene-speech)(?:/.*)?)?)$#i',
            '',
            $base,
        );

        return rtrim($base, '/');
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitNegativePrompt(string $prompt): array
    {
        $pattern = '/\nAvoid:\s*/i';
        if (preg_match_all($pattern, $prompt, $matches, PREG_OFFSET_CAPTURE) && $matches[0] !== []) {
            // 取最后一个 Avoid:——生图服务总是把负面词追加在提示词末尾。
            $last = $matches[0][count($matches[0]) - 1];
            $offset = (int) $last[1];

            return [
                trim(substr($prompt, 0, $offset)),
                trim(substr($prompt, $offset + strlen($last[0]))),
            ];
        }

        return [trim($prompt), ''];
    }

    /**
     * @return array<int, string>
     */
    protected function extractRbqImages(string $bytes, string $contentType): array
    {
        if ($bytes === '') {
            return [];
        }

        $isZip = str_starts_with($bytes, "PK\x03\x04")
            || str_starts_with($bytes, "PK\x05\x06")
            || str_contains($contentType, 'zip');
        if ($isZip) {
            if (! class_exists(ZipArchive::class)) {
                throw new RuntimeException('服务器未启用 ZipArchive，无法解析 RBQ 返回的图片压缩包');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'rbq-img-');
            if ($tmp === false) {
                throw new RuntimeException('无法创建临时文件解析图片');
            }
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive;
            $opened = $zip->open($tmp);
            if ($opened !== true) {
                @unlink($tmp);
                throw new RuntimeException('RBQ 返回的图片压缩包无法解析');
            }
            $images = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || str_starts_with(basename($name), '.')) {
                    continue;
                }
                $data = $zip->getFromIndex($i);
                if (is_string($data) && $this->imageExtension($data) !== '') {
                    $images[] = $data;
                }
            }
            $zip->close();
            @unlink($tmp);

            return $images;
        }

        if (str_contains($contentType, 'image/') || $this->imageExtension($bytes) !== '') {
            return [$bytes];
        }

        return [];
    }

    protected function imageExtension(string $bytes): string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return '';
    }

    protected function rbqMessageFromJson(array $json): string
    {
        $message = $json['error']['message']
            ?? $json['error']
            ?? $json['message']
            ?? $json['detail']
            ?? '未知错误';
        if (is_array($message)) {
            $message = json_encode($message, JSON_UNESCAPED_UNICODE) ?: '未知错误';
        }

        return mb_substr((string) $message, 0, 500);
    }

    protected function rbqError($response): RuntimeException
    {
        $status = (int) $response->status();
        $json = $response->json();
        $message = is_array($json) ? $this->rbqMessageFromJson($json) : mb_substr((string) $response->body(), 0, 500);

        $prefix = match ($status) {
            401, 403 => 'RBQ 鉴权失败：',
            402 => 'RBQ 算力点数不足：',
            429 => 'RBQ 请求过于频繁：',
            default => 'RBQ 接口错误（HTTP '.$status.'）：',
        };

        return new RuntimeException($prefix.($message !== '' ? $message : '未知错误'));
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
