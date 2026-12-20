<?php

namespace App\Services;

use App\Exceptions\CreationException;
use App\Models\ApiConnection;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\MessageCreation;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 角色回复级 AI 创作：一条助手消息 → 翻译 / 生图 / 语音。
 *
 * 每个产物都在 message_creations 中记录来源消息、参数、结果与错误；
 * 翻译与同一参数的语音会复用已完成记录，避免重复扣费，传 refresh=true 可强制重做。
 */
class MessageCreationService
{
    public const TYPE_TRANSLATION = 'translation';

    public const TYPE_IMAGE = 'image';

    public const TYPE_VOICE = 'voice';

    /** 翻译目标语言白名单（value => 给模型与界面展示的名称） */
    public const TARGET_LANGUAGES = [
        'zh-CN' => '简体中文',
        'zh-TW' => '繁體中文',
        'en' => 'English',
        'ja' => '日本語',
        'ko' => '한국어',
    ];

    public function __construct(protected MiniMaxMediaService $media, protected BillingService $billing) {}

    public function activeConnection(string $type, ?int $tenantId): ?ApiConnection
    {
        return ApiConnection::query()
            ->where('model_type', $type)
            ->where('status', 'active')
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
     * @param  array<int, string>  $base
     * @return array<int, string>
     */
    public function modelsFor(string $type, ?ApiConnection $connection): array
    {
        $base = $type === self::TYPE_IMAGE
            ? MiniMaxMediaService::IMAGE_MODELS
            : MiniMaxMediaService::TTS_MODELS;

        return array_values(array_unique(array_filter(array_merge(
            [$connection?->default_model],
            $base,
        ))));
    }

    /** 翻译：调用当前可用的对话模型，把这一条角色回复翻译成指定语言。 */
    public function translate(
        ChatSession $session,
        ChatMessage $message,
        ?string $targetLang,
        bool $refresh,
        ?int $tenantId,
    ): MessageCreation {
        $source = trim((string) $message->content);
        if ($source === '') {
            throw ValidationException::withMessages(['message' => ['这条回复没有可翻译的内容']]);
        }

        $target = $this->resolveTargetLanguage($source, $targetLang);
        if (! array_key_exists($target, self::TARGET_LANGUAGES)) {
            throw ValidationException::withMessages(['target_lang' => ['不支持的翻译目标语言']]);
        }
        $targetLabel = self::TARGET_LANGUAGES[$target];
        $hash = hash('sha256', $source);

        if (! $refresh) {
            $existing = $this->completedCreations($message, self::TYPE_TRANSLATION)
                ->first(fn (MessageCreation $item): bool => $item->source_hash === $hash
                    && ($item->params['target_lang'] ?? null) === $target);
            if ($existing) {
                return $existing;
            }
        }

        $connection = $this->chatConnectionFor($session, $this->tenantFor($session, $tenantId));
        if (! $connection || blank($connection->base_url)) {
            throw new CreationException('未配置可用的对话模型连接，无法翻译', 503);
        }

        $model = $connection->default_model ?: 'gpt-4o-mini';
        $creation = $this->createPending($session, $message, self::TYPE_TRANSLATION, [
            'target_lang' => $target,
            'target_label' => $targetLabel,
        ], $source, $hash, $connection->provider, $model);
        $started = microtime(true);
        $translationMessages = [
            [
                'role' => 'system',
                'content' => 'You are a professional translator. Translate the user-supplied text into '
                    .$targetLabel.' ('.$target.'). Preserve the original meaning, tone, names, paragraphs and Markdown formatting. Return only the translation, with no notes, explanations, or surrounding quotes.',
            ],
            ['role' => 'user', 'content' => $source],
        ];
        // 按原文长度估算译文篇幅上限，避免短句翻译预授权过高；长文本仍有 4096 上限。
        $translationCap = max(1, (int) config('billing.translation_max_output_tokens', 4096));
        $translationMaxTokens = max(256, min($translationCap, $this->billing->estimateTextTokens($source) + 256));
        $timeoutSeconds = max(1, (int) config('billing.chat_timeout_seconds', 180));
        $httpStartedAt = null;
        $billingRecord = null;

        try {
            $billingRecord = $this->billing->holdTokenUsage(
                User::findOrFail($session->user_id),
                $model,
                'chat',
                $translationMessages,
                $translationMaxTokens,
                'message_creation:'.$creation->id.':translation',
                'translation',
                [
                    'provider' => $connection->provider,
                    'api_connection_id' => $connection->id,
                    'chat_session_id' => $session->id,
                    'chat_message_id' => $message->id,
                    'message_creation_id' => $creation->id,
                ],
            );
            $request = Http::withToken((string) $connection->api_key_encrypted)
                ->acceptJson()
                ->timeout($timeoutSeconds);
            if ($connection->provider === ApiConnection::PROVIDER_MINIMAX && ($ca = MiniMaxMediaService::caBundle())) {
                $request = $request->withOptions(['verify' => $ca]);
            }

            $httpStartedAt = microtime(true);
            $response = $request->post(rtrim((string) $connection->base_url, '/').'/chat/completions', [
                'model' => $model,
                'messages' => $translationMessages,
                'temperature' => 0.2,
                'max_tokens' => $translationMaxTokens,
                'stream' => false,
            ]);

            $json = $response->json();
            if (! $response->successful()) {
                throw new \RuntimeException($this->upstreamError(is_array($json) ? $json : [], $response->status()));
            }
            if (! is_array($json)) {
                throw new \RuntimeException('翻译模型返回了无法解析的响应');
            }
            if (! empty($json['base_resp']['status_code'])) {
                throw new \RuntimeException((string) ($json['base_resp']['status_msg'] ?? '翻译模型返回错误'));
            }
            if (isset($json['error'])) {
                $err = $json['error'];
                throw new \RuntimeException(is_array($err)
                    ? (string) ($err['message'] ?? '翻译模型返回错误')
                    : (string) $err);
            }

            $text = $json['choices'][0]['message']['content'] ?? null;
            if (is_array($text)) {
                $text = collect($text)->map(fn ($part): string => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part)->implode('');
            }
            if (! is_string($text) || trim($text) === '') {
                throw new \RuntimeException('翻译模型没有返回内容');
            }

            $usage = is_array($json['usage'] ?? null) ? $this->billing->normalizeUpstreamUsage($json['usage']) : null;
            if (! $usage || (($usage['input_tokens'] + $usage['output_tokens']) === 0)) {
                $usage = [
                    'input_tokens' => $this->billing->estimateMessagesTokens($translationMessages),
                    'cached_input_tokens' => 0,
                    'cache_write_tokens' => 0,
                    'output_tokens' => $this->billing->estimateTextTokens(trim($text)),
                    'reasoning_tokens' => 0,
                    'usage_source' => 'estimated',
                ];
            } else {
                $usage['usage_source'] = 'upstream';
            }
            $billed = $this->billing->settleToken($billingRecord->id, $usage);

            $creation->update([
                'status' => 'completed',
                'result' => [
                    'text' => trim($text),
                    'target_lang' => $target,
                    'target_label' => $targetLabel,
                    'billing' => [
                        'points' => (int) $billed->rounded_points,
                        'coins' => (int) $billed->charged_coins,
                        'diamonds' => (int) $billed->charged_diamonds,
                        'tokens' => (int) $billed->total_tokens,
                        'usage_source' => $billed->usage_source,
                    ],
                ],
                'error' => null,
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);

            return $creation;
        } catch (Throwable $e) {
            $timedOut = $billingRecord && $httpStartedAt !== null && (
                microtime(true) >= $httpStartedAt + $timeoutSeconds - 0.5
                || preg_match('/cURL error 28|timed out|timeout/i', $e->getMessage())
            );
            $timeoutMessage = '模型请求超过 '.$timeoutSeconds.' 秒未完成，已中断（按输入 token + '.$this->billing->timeoutPenaltyPoints().' 积分计费）';
            if ($billingRecord) {
                try {
                    if ($timedOut) {
                        $this->billing->settleTimeout($billingRecord->id, [
                            'input_tokens' => $this->billing->estimateMessagesTokens($translationMessages),
                            'cached_input_tokens' => 0,
                            'cache_write_tokens' => 0,
                            'output_tokens' => 0,
                            'reasoning_tokens' => 0,
                        ], $timeoutMessage);
                    } else {
                        $this->billing->release($billingRecord->id, $e->getMessage(), 'failed');
                    }
                } catch (Throwable $ignored) {
                }
            }
            $errorMessage = $timedOut ? $timeoutMessage : $e->getMessage();
            $creation->update([
                'status' => 'failed',
                'error' => mb_substr($errorMessage, 0, 1000),
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);

            if ($timedOut) {
                throw new CreationException($timeoutMessage, 504);
            }
            throw $e;
        }
    }

    /** 生图：以这一条角色回复为默认提示词，调用当前可用的生图模型连接。 */
    public function generateImage(
        ChatSession $session,
        ChatMessage $message,
        array $data,
        ?int $tenantId,
    ): MessageCreation {
        $source = (string) $message->content;
        $hash = hash('sha256', $source);
        $connection = $this->activeConnection(self::TYPE_IMAGE, $this->tenantFor($session, $tenantId));
        $media = $this->media->using($connection);

        if (! $media->configured()) {
            throw new CreationException(
                $connection
                    ? '当前生图模型连接未配置 API Key，无法生成图片'
                    : '未配置 MINIMAX_API_KEY，无法生成图片',
                503,
            );
        }

        $models = $this->modelsFor(self::TYPE_IMAGE, $connection);
        $model = (string) ($data['model'] ?? ($connection?->default_model ?: ApiConnection::IMAGE_DEFAULT_MODEL));
        if (! in_array($model, $models, true)) {
            throw ValidationException::withMessages(['model' => ['所选生图模型不可用']]);
        }
        $aspect = (string) ($data['aspect_ratio'] ?? '1:1');
        if (! in_array($aspect, MiniMaxMediaService::ASPECT_RATIOS, true)) {
            throw ValidationException::withMessages(['aspect_ratio' => ['不支持的图片比例']]);
        }
        $count = (int) ($data['n'] ?? 1);
        if ($count < 1 || $count > 4) {
            throw ValidationException::withMessages(['n' => ['生成数量需在 1–4 之间']]);
        }
        $prompt = trim((string) ($data['prompt'] ?? ''));
        if ($prompt === '') {
            $prompt = $this->promptFromMessage($source);
        }
        if ($prompt === '') {
            throw ValidationException::withMessages(['prompt' => ['这条回复没有可用于生成图片的内容']]);
        }
        $prompt = mb_substr($prompt, 0, 1500);
        $optimizer = array_key_exists('prompt_optimizer', $data) ? (bool) $data['prompt_optimizer'] : true;

        $creation = $this->createPending($session, $message, self::TYPE_IMAGE, [
            'prompt' => $prompt,
            'model' => $model,
            'aspect_ratio' => $aspect,
            'n' => $count,
            'prompt_optimizer' => $optimizer,
        ], $source, $hash, $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX, $model);
        $started = microtime(true);
        $billingRecord = null;

        try {
            $billingRecord = $this->billing->holdMediaUsage(
                User::findOrFail($session->user_id),
                $model,
                'image',
                $count,
                'message_creation:'.$creation->id.':image',
                'image',
                [
                    'provider' => $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
                    'api_connection_id' => $connection?->id,
                    'chat_session_id' => $session->id,
                    'chat_message_id' => $message->id,
                    'message_creation_id' => $creation->id,
                ],
            );
            $result = $media->generateImages($prompt, $model, $aspect, $count, $optimizer);
            $files = is_array($result['files'] ?? null) ? $result['files'] : [];
            if ($files === []) {
                throw new \RuntimeException('图像接口没有返回图片');
            }
            $urls = array_map(fn (string $file): string => '/api/v1/media/images/'.$file, $files);
            $billed = $this->billing->settleMedia($billingRecord->id, count($files));

            $creation->update([
                'status' => 'completed',
                'result' => [
                    'files' => $files,
                    'urls' => $urls,
                    'aspect_ratio' => $aspect,
                    'prompt' => $prompt,
                    'billing' => [
                        'points' => (int) $billed->rounded_points,
                        'coins' => (int) $billed->charged_coins,
                        'diamonds' => (int) $billed->charged_diamonds,
                        'unit_count' => (float) $billed->unit_count,
                    ],
                ],
                'error' => null,
                'latency_ms' => (int) ($result['latency_ms'] ?? round((microtime(true) - $started) * 1000)),
            ]);

            return $creation;
        } catch (Throwable $e) {
            if ($billingRecord) {
                try {
                    $this->billing->release($billingRecord->id, $e->getMessage(), 'failed');
                } catch (Throwable $ignored) {
                }
            }
            $creation->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);

            throw $e;
        }
    }

    /** 语音：把这一条角色回复转成语音，调用当前可用的 TTS模型连接。 */
    public function generateVoice(
        ChatSession $session,
        ChatMessage $message,
        array $data,
        ?int $tenantId,
    ): MessageCreation {
        $source = (string) $message->content;
        $hash = hash('sha256', $source);
        $connection = $this->activeConnection(ApiConnection::TYPE_TTS, $this->tenantFor($session, $tenantId));
        $media = $this->media->using($connection);

        if (! $media->configured()) {
            throw new CreationException(
                $connection
                    ? '当前 TTS模型连接未配置 API Key，无法生成语音'
                    : '未配置 MINIMAX_API_KEY，无法生成语音',
                503,
            );
        }

        $models = $this->modelsFor(ApiConnection::TYPE_TTS, $connection);
        $model = (string) ($data['model'] ?? ($connection?->default_model ?: ApiConnection::TTS_DEFAULT_MODEL));
        if (! in_array($model, $models, true)) {
            throw ValidationException::withMessages(['model' => ['所选语音模型不可用']]);
        }

        $voiceIds = array_column(MiniMaxMediaService::VOICES, 'id');
        $voiceId = (string) ($data['voice_id'] ?? ($voiceIds[0] ?? 'female-shaonv'));
        if (! in_array($voiceId, $voiceIds, true)) {
            throw ValidationException::withMessages(['voice_id' => ['所选音色不可用']]);
        }
        $voiceName = (string) (collect(MiniMaxMediaService::VOICES)->firstWhere('id', $voiceId)['name'] ?? $voiceId);
        $format = (string) ($data['format'] ?? 'mp3');
        if (! in_array($format, ['mp3', 'wav', 'flac'], true)) {
            throw ValidationException::withMessages(['format' => ['不支持的音频格式']]);
        }
        $speed = max(0.5, min(2.0, (float) ($data['speed'] ?? 1.0)));
        $volume = max(0.1, min(10.0, (float) ($data['volume'] ?? 1.0)));
        $pitch = max(-12, min(12, (int) ($data['pitch'] ?? 0)));

        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '') {
            $text = $this->speechTextFromMessage($source);
        }
        if ($text === '') {
            throw ValidationException::withMessages(['text' => ['这条回复没有可用于生成语音的内容']]);
        }
        $text = mb_substr($text, 0, 2000);
        $refresh = (bool) ($data['refresh'] ?? false);

        $params = [
            'text' => $text,
            'model' => $model,
            'voice_id' => $voiceId,
            'voice_name' => $voiceName,
            'speed' => $speed,
            'volume' => $volume,
            'pitch' => $pitch,
            'format' => $format,
        ];

        if (! $refresh) {
            $existing = $this->completedCreations($message, self::TYPE_VOICE)
                ->first(function (MessageCreation $item) use ($hash, $params): bool {
                    $p = is_array($item->params) ? $item->params : [];

                    return $item->source_hash === $hash
                        && ($p['text'] ?? null) === $params['text']
                        && ($p['voice_id'] ?? null) === $params['voice_id']
                        && ($p['model'] ?? null) === $params['model']
                        && ($p['format'] ?? null) === $params['format']
                        && (float) ($p['speed'] ?? 0) === (float) $params['speed']
                        && (float) ($p['volume'] ?? 0) === (float) $params['volume']
                        && (int) ($p['pitch'] ?? -999) === (int) $params['pitch'];
                });
            if ($existing) {
                return $existing;
            }
        }

        $creation = $this->createPending(
            $session,
            $message,
            self::TYPE_VOICE,
            $params,
            $source,
            $hash,
            $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
            $model,
        );
        $started = microtime(true);
        $billingRecord = null;

        try {
            $billingRecord = $this->billing->holdMediaUsage(
                User::findOrFail($session->user_id),
                $model,
                'tts',
                $this->billing->estimateSpeechSeconds($text, $speed),
                'message_creation:'.$creation->id.':voice',
                'voice',
                [
                    'provider' => $connection?->provider ?: ApiConnection::PROVIDER_MINIMAX,
                    'api_connection_id' => $connection?->id,
                    'chat_session_id' => $session->id,
                    'chat_message_id' => $message->id,
                    'message_creation_id' => $creation->id,
                ],
            );
            $result = $media->generateSpeech(
                $text,
                $voiceId,
                $model,
                $speed,
                $volume,
                $pitch,
                $format,
            );
            $bytes = (string) ($result['bytes'] ?? '');
            if ($bytes === '') {
                throw new \RuntimeException('语音接口没有返回音频');
            }

            File::ensureDirectoryExists($media->voicesDir());
            $file = Str::uuid()->toString().'.'.$format;
            file_put_contents($media->voicesDir().DIRECTORY_SEPARATOR.$file, $bytes);
            $billed = $this->billing->settleMedia(
                $billingRecord->id,
                $this->billing->speechSeconds($result['duration_ms'] ?? null, $text, $speed),
            );

            $creation->update([
                'status' => 'completed',
                'result' => [
                    'file' => $file,
                    'url' => '/api/v1/media/voices/'.$file,
                    'voice_id' => $voiceId,
                    'voice_name' => $voiceName,
                    'format' => $format,
                    'file_size' => strlen($bytes),
                    'duration_ms' => $result['duration_ms'] ?? null,
                    'billing' => [
                        'points' => (int) $billed->rounded_points,
                        'coins' => (int) $billed->charged_coins,
                        'diamonds' => (int) $billed->charged_diamonds,
                        'unit_count' => (float) $billed->unit_count,
                    ],
                ],
                'error' => null,
                'latency_ms' => (int) ($result['latency_ms'] ?? round((microtime(true) - $started) * 1000)),
            ]);

            return $creation;
        } catch (Throwable $e) {
            if ($billingRecord) {
                try {
                    $this->billing->release($billingRecord->id, $e->getMessage(), 'failed');
                } catch (Throwable $ignored) {
                }
            }
            $creation->update([
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);

            throw $e;
        }
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, MessageCreation> */
    protected function completedCreations(ChatMessage $message, string $type)
    {
        return MessageCreation::query()
            ->where('chat_message_id', $message->id)
            ->where('type', $type)
            ->where('status', 'completed')
            ->orderByDesc('id')
            ->get();
    }

    protected function createPending(
        ChatSession $session,
        ChatMessage $message,
        string $type,
        array $params,
        string $source,
        string $hash,
        ?string $provider,
        ?string $model,
    ): MessageCreation {
        return MessageCreation::create([
            'tenant_id' => $session->tenant_id ?: null,
            'user_id' => $session->user_id,
            'chat_session_id' => $session->id,
            'chat_message_id' => $message->id,
            'type' => $type,
            'status' => 'pending',
            'source_hash' => $hash,
            'source_text' => $source,
            'params' => $params,
            'provider' => $provider,
            'model' => $model,
        ]);
    }

    protected function tenantFor(ChatSession $session, ?int $fallback): ?int
    {
        return $session->tenant_id ? (int) $session->tenant_id : $fallback;
    }

    protected function chatConnectionFor(ChatSession $session, ?int $tenantId): ?ApiConnection
    {
        $bound = $session->connection;
        if ($bound
            && $bound->model_type === ApiConnection::TYPE_CHAT
            && $bound->status === 'active'
            && ($bound->tenant_id === null || ($tenantId !== null && (int) $bound->tenant_id === $tenantId))) {
            return $bound;
        }

        return $this->activeConnection(ApiConnection::TYPE_CHAT, $tenantId);
    }

    protected function resolveTargetLanguage(string $source, ?string $target): string
    {
        if ($target !== null && $target !== '') {
            return $target;
        }
        if (preg_match('/[\x{3040}-\x{30FF}]/u', $source) || preg_match('/[\x{AC00}-\x{D7AF}]/u', $source)) {
            return 'zh-CN';
        }
        if (preg_match('/[\x{4E00}-\x{9FFF}]/u', $source)) {
            return 'en';
        }

        return 'zh-CN';
    }

    protected function promptFromMessage(string $source, int $limit = 1500): string
    {
        $plain = preg_replace('/```[\s\S]*?```/u', ' ', $source) ?? $source;
        $plain = preg_replace('/[#>*_`~\-\[\]()!]/u', ' ', $plain) ?? $plain;
        $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
        if ($plain === '') {
            $plain = trim($source);
        }

        return mb_substr($plain, 0, $limit);
    }

    protected function speechTextFromMessage(string $source): string
    {
        return $this->promptFromMessage($source, 2000);
    }

    protected function upstreamError(array $json, int $status): string
    {
        $message = $json['error']['message']
            ?? $json['base_resp']['status_msg']
            ?? $json['message']
            ?? null;
        if (is_array($message)) {
            $message = json_encode($message, JSON_UNESCAPED_UNICODE);
        }
        if (is_string($message) && trim($message) !== '') {
            return '翻译模型错误：'.$message;
        }

        return '翻译模型返回 HTTP '.$status;
    }
}
