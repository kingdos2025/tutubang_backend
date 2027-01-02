<?php

namespace App\Services;

use App\Exceptions\CreationException;
use App\Exceptions\BillingException;
use App\Models\ApiConnection;
use App\Models\ChatMessage;
use App\Models\ChatModelCallLog;
use App\Models\ChatSession;
use App\Models\ImagePromptSetting;
use App\Models\MessageCreation;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    /** 生图提示词编译风格预设 */
    public const IMAGE_PROMPT_STYLES = [
        'auto' => '根据剧情气质自动选择最合适的精致插画或动画画风，不额外限制题材。',
        'anime' => '高品质日系动画插画，干净线稿、赛璐璐上色、精致五官与眼神、电影感构图。',
        'cinematic' => '电影剧照感概念艺术，戏剧化打光、浅景深、体积光、丰富环境细节、宽银幕构图。',
        'realistic' => '写实摄影，自然皮肤与材质纹理、真实光线、50mm 镜头、浅景深、高级质感。',
        'watercolor' => '柔和的水彩插画，纸纹、自然晕染、清透配色、细腻手绘笔触。',
        'ink' => '中国水墨画风格，留白、墨色晕染、写意笔触、古典东方氛围。',
        'illustration' => '精致商业插画，干净线条、丰富配色、细腻光影、高完成度。',
    ];

    public const IMAGE_PROMPT_STYLE_LABELS = [
        'auto' => '自动匹配场景',
        'anime' => '日系动画插画',
        'cinematic' => '电影感概念艺术',
        'realistic' => '写实摄影',
        'watercolor' => '水彩插画',
        'ink' => '中国水墨',
        'illustration' => '精致插画',
    ];

    /**
     * 生图尺度配置：改这个变量即可固定清水 / R / X。
     * sfw = 清水，sensitive = R 档，explicit = X 档。
     */
    public const IMAGE_PROMPT_RATING = 'explicit';

    public const IMAGE_PROMPT_RATINGS = [
        'sfw' => '清水：无裸露与性暗示。scene 必须以 sfw 开头；负面词排除 nipples, pussy, penis。',
        'sensitive' => 'R 档：仅限明确成年人的暧昧、湿衣透视、内衣、掀裙、破丝袜，未露私处。scene 必须以 rating:sensitive 开头，禁止写 sfw；正向写明实际遮挡衣物；负面词排除 nipples, exposed nipples, pussy, penis, uncensored, explicit。',
        'explicit' => 'X 档：仅限明确成年人的露点、全裸或性行为。scene 必须以 nsfw, rating:explicit 开头；负面词排除 censored, mosaic censoring, bar censor。',
    ];

    public const IMAGE_PROMPT_RATING_LABELS = [
        'sfw' => '清水',
        'sensitive' => 'R 档',
        'explicit' => 'X 档',
    ];

    /**
     * 生图导演规则：auto = 智能自由视角，1p = 第一人称。
     * 提示词文件在 resources/prompts/image/，提交顺序为 prefix → rule → suffix → service。
     */
    public const IMAGE_PROMPT_RULE = 'auto';

    public function __construct(
        protected MiniMaxMediaService $media,
        protected BillingService $billing,
        protected ChatModelCallLogger $callLogger,
    ) {}

    /** @return \Illuminate\Support\Collection<int, ApiConnection> */
    public function activeConnections(string $type, ?int $tenantId)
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

    public function activeConnection(string $type, ?int $tenantId): ?ApiConnection
    {
        return $this->activeConnections($type, $tenantId)->first();
    }

    /**
     * 根据请求选择的模型解析对应连接和最终模型名。
     *
     * @return array{0: ?ApiConnection, 1: string}
     */
    public function resolveMediaTarget(string $type, ?string $requestedModel, ?int $tenantId): array
    {
        $connections = $this->activeConnections($type, $tenantId);
        $requested = trim((string) $requestedModel);

        if ($connections->isEmpty()) {
            $model = $requested !== '' ? $requested : ($type === self::TYPE_IMAGE
                ? ApiConnection::IMAGE_DEFAULT_MODEL
                : ApiConnection::TTS_DEFAULT_MODEL);
            if (! in_array($model, MiniMaxMediaService::standardModels($type), true)) {
                throw ValidationException::withMessages([
                    'model' => [$type === self::TYPE_IMAGE ? '所选生图模型不可用' : '所选语音模型不可用'],
                ]);
            }

            return [null, $model];
        }

        $connection = MiniMaxMediaService::connectionForModel($connections, $type, $requested);
        if (! $connection) {
            throw ValidationException::withMessages([
                'model' => [$type === self::TYPE_IMAGE ? '所选生图模型不可用' : '所选语音模型不可用'],
            ]);
        }
        $model = $requested !== ''
            ? $requested
            : (string) ($connection->default_model ?: ($type === self::TYPE_IMAGE
                ? ApiConnection::IMAGE_DEFAULT_MODEL
                : ApiConnection::TTS_DEFAULT_MODEL));

        return [$connection, $model];
    }

    /** 翻译：调用当前可用的对话模型，把这一条角色回复翻译成指定语言。 */
    public function translate(
        ChatSession $session,
        ChatMessage $message,
        ?string $targetLang,
        bool $refresh,
        ?int $tenantId,
    ): MessageCreation {
        $source = trim(app(MvuService::class)->messageBody($message));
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

    /**
     * 生图提示词编译：根据目标角色回复、最近上下文与角色外观设定，调用文本模型生成
     * NovelAI / Danbooru 标签风格的结构化画面 prompt / negative prompt，
     * 并按普通对话 token 计费（purpose=image_prompt）。
     *
     * @return array{prompt:string,negative:string,summary:string,style:string,style_label:string,compiler_model:string,compiler_provider:string,billing:array}
     */
    public function compileImagePrompt(ChatSession $session, ChatMessage $message, array $data = [], ?int $tenantId = null): array
    {
        $style = (string) ($data['style'] ?? 'auto');
        if (! array_key_exists($style, self::IMAGE_PROMPT_STYLES)) {
            $style = 'auto';
        }
        $hint = trim((string) ($data['hint'] ?? ''));
        if (mb_strlen($hint) > 500) {
            $hint = mb_substr($hint, 0, 500);
        }
        $rating = $this->normalizeImagePromptRating((string) ($data['rating'] ?? self::IMAGE_PROMPT_RATING));

        $tenant = $this->tenantFor($session, $tenantId);
        $target = $this->resolveImagePromptTarget($session, $tenant);
        $connection = $target['connection'];
        $model = $target['model'];

        $character = $session->character;
        $appearance = trim((string) ($character?->image_appearance ?? ''));
        if ($appearance === '') {
            $appearance = trim((string) ($character?->description ?? '')."\n".(string) ($character?->personality ?? ''));
        }
        if (mb_strlen($appearance) > 1800) {
            $appearance = mb_substr($appearance, 0, 1800);
        }

        $mvu = app(MvuService::class);
        $recent = $session->messages()
            ->where('id', '<=', $message->id)
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->reverse();
        $contextLines = [];
        foreach ($recent as $item) {
            $body = $item->role === 'assistant' ? $mvu->messageBody($item) : (string) $item->content;
            $text = preg_replace('/\s+/u', ' ', $body) ?? $body;
            $limit = (int) $item->id === (int) $message->id ? 2000 : 800;
            if (mb_strlen($text) > $limit) {
                $text = mb_substr($text, 0, $limit).'…';
            }
            $contextLines[] = strtoupper((string) $item->role).': '.trim($text);
        }

        $systemPrompt = $this->imagePromptSystemPrompt($rating);

        $storyBody = trim($mvu->messageBody($message));
        if (mb_strlen($storyBody) > 2000) {
            $storyBody = mb_substr($storyBody, 0, 2000);
        }

        $dossier = $this->imagePromptCharacterDossier($session, $message);
        $userContent = "角色名：".($character?->name ?: '未命名角色')."\n"
            ."角色外观锚点：".($appearance !== '' ? $appearance : '未提供，请仅从目标片段中提取可见外观')."\n"
            .($dossier !== '' ? "角色档案（当前可见状态，画面中的服装、身体、地点与物品须与此一致）：\n".$dossier."\n" : '')
            ."画风要求：".self::IMAGE_PROMPT_STYLES[$style]."\n"
            ."画面尺度：".self::IMAGE_PROMPT_RATING_LABELS[$rating].'（rating="'.$rating.'"）。'.self::IMAGE_PROMPT_RATINGS[$rating]."必须按该档输出，不得自行升降档。\n"
            ."用户补充要求：".($hint !== '' ? $hint : '无')."\n"
            ."limits.min：1\n"
            ."limits.max：1\n"
            ."story.current：\n"
            .$storyBody."\n"
            ."最近对话（最后一条 ASSISTANT 是本次要画的目标片段）：\n"
            .implode("\n", $contextLines);

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userContent],
        ];
        $maxTokens = max(256, min(4096, (int) config('billing.image_prompt_max_tokens', 1400)));
        $timeoutSeconds = max(1, (int) config('billing.chat_timeout_seconds', 180));
        $httpStartedAt = null;
        $billingRecord = null;
        $callLog = null;
        $callLogStartedAt = null;
        $callLogJson = null;
        $callLogContent = '';
        $callLogReasoning = '';

        try {
            $billingRecord = $this->billing->holdTokenUsage(
                User::findOrFail($session->user_id),
                $model,
                'chat',
                $messages,
                $maxTokens,
                'image_prompt:'.$message->id.':'.Str::uuid()->toString(),
                'image_prompt',
                [
                    'provider' => $connection->provider,
                    'api_connection_id' => $connection->id,
                    'chat_session_id' => $session->id,
                    'chat_message_id' => $message->id,
                ],
            );

            $request = Http::withToken((string) $connection->api_key_encrypted)
                ->acceptJson()
                ->timeout($timeoutSeconds);
            if ($connection->provider === ApiConnection::PROVIDER_MINIMAX && ($ca = MiniMaxMediaService::caBundle())) {
                $request = $request->withOptions(['verify' => $ca]);
            }

            $httpStartedAt = microtime(true);
            $modelMessages = $messages;
            $compiledText = '';
            $decoded = null;
            $parsed = null;
            $lastCompileFailure = '';
            $compileAttempts = 2;
            for ($compileAttempt = 1; $compileAttempt <= $compileAttempts; $compileAttempt++) {
                $requestMessages = $messages;
                if ($compileAttempt > 1) {
                    // 有些上游模型会把 JSON 包在代码块或额外解释里，甚至带尾逗号/未转义换行。
                    // 第一次失败时用一句纠正提示重试一次；同一笔计费在解析成功后才结算。
                    $requestMessages[] = [
                        'role' => 'user',
                        'content' => $lastCompileFailure === 'empty'
                            ? '上一次回复没有返回任何正文。请直接输出完整 JSON 对象：以 { 开头、以 } 结尾；不要 Markdown 代码块或解释；必须包含 shouldDraw、reason、segments、end_state；segments 只保留 1 段，且该段必须包含 label、anchor、rating、scene、negative、characters。'
                            : '上一次回复无法解析为合法 JSON。请重新只输出一个 JSON 对象：以 { 开头、以 } 结尾；不要 Markdown 代码块或解释；字符串内不要使用字面换行或尾逗号；必须包含 shouldDraw、reason、segments、end_state；segments 只保留 1 段，且该段必须包含 label、anchor、rating、scene、negative、characters。',
                    ];
                }
                $payload = [
                    'model' => $model,
                    'messages' => $requestMessages,
                    'temperature' => $compileAttempt > 1 ? 0.15 : 0.35,
                    'max_tokens' => $maxTokens,
                    'stream' => false,
                ];
                // 对话调试器：记录生图提示词编译真正发给上游的最终提示词与完整输出。
                $callLog = $this->callLogger->start($session, $connection, $payload, 'image_prompt', $message->id);
                $callLogStartedAt = microtime(true);
                $httpStartedAt = $callLogStartedAt;
                $callLogJson = null;
                $callLogContent = '';
                $callLogReasoning = '';
                $response = $request->post(rtrim((string) $connection->base_url, '/').'/chat/completions', $payload);

                $json = $response->json();
                $callLogJson = is_array($json) ? $json : null;
                if (! $response->successful()) {
                    throw new \RuntimeException($this->upstreamError(is_array($json) ? $json : [], $response->status()));
                }
                if (! is_array($json)) {
                    throw new \RuntimeException('提示词编译模型返回了无法解析的响应');
                }
                if (! empty($json['base_resp']['status_code'])) {
                    throw new \RuntimeException((string) ($json['base_resp']['status_msg'] ?? '提示词编译模型返回错误'));
                }
                if (isset($json['error'])) {
                    $err = $json['error'];
                    throw new \RuntimeException(is_array($err)
                        ? (string) ($err['message'] ?? '提示词编译模型返回错误')
                        : (string) $err);
                }

                $messageData = is_array($json['choices'][0]['message'] ?? null) ? $json['choices'][0]['message'] : [];
                $compiledText = $this->extractImagePromptMessageText($messageData['content'] ?? null);
                $callLogContent = $compiledText;
                $callLogReasoning = $this->extractImagePromptMessageText(
                    $messageData['reasoning_content'] ?? ($messageData['reasoning'] ?? null),
                );
                $finishReason = is_scalar($json['choices'][0]['finish_reason'] ?? null)
                    ? (string) $json['choices'][0]['finish_reason']
                    : '';
                $failure = null;
                if (trim($compiledText) === '') {
                    $failure = $this->emptyImagePromptContentMessage($finishReason, $callLogReasoning, $maxTokens);
                    Log::warning('image_prompt.empty_content', [
                        'attempt' => $compileAttempt,
                        'provider' => $connection->provider,
                        'model' => $model,
                        'finish_reason' => $finishReason,
                        'reasoning_length' => mb_strlen($callLogReasoning),
                        'reasoning_preview' => mb_substr($callLogReasoning, 0, 400),
                    ]);
                } else {
                    $decoded = $this->decodeImagePromptJson($compiledText);
                    $parsed = is_array($decoded)
                        ? $this->normalizeCompiledImagePrompt($decoded, $storyBody)
                        : null;
                    if (is_array($parsed) && trim((string) ($parsed['prompt'] ?? '')) !== '') {
                        $modelMessages = $requestMessages;
                        break;
                    }
                    Log::warning('image_prompt.invalid_json', [
                        'attempt' => $compileAttempt,
                        'provider' => $connection->provider,
                        'model' => $model,
                        'finish_reason' => $finishReason,
                        'length' => strlen($compiledText),
                        'preview' => mb_substr($compiledText, 0, 600),
                        'tail' => mb_substr($compiledText, -200),
                    ]);
                    $failure = ! is_array($decoded)
                        ? '提示词编译结果不是有效 JSON，请重试'
                        : '提示词编译结果缺少可用画面字段，请重试';
                }
                if ($compileAttempt >= $compileAttempts) {
                    throw new \RuntimeException($failure ?? '提示词编译结果缺少可用画面字段，请重试');
                }
                $lastCompileFailure = trim($compiledText) === '' ? 'empty' : 'invalid';
                $this->finishImagePromptCallLog(
                    $callLog,
                    'failed',
                    (float) $callLogStartedAt,
                    $callLogJson,
                    $callLogContent,
                    $callLogReasoning,
                    $failure ?? '提示词编译失败，正在重试',
                );
                $callLog = null;
            }

            $prompt = trim((string) ($parsed['prompt'] ?? ''));
            $negative = trim((string) ($parsed['negative'] ?? ''));
            $summary = trim((string) ($parsed['summary'] ?? ''));
            if ($prompt === '') {
                throw new \RuntimeException('提示词编译结果缺少可用画面字段，请重试');
            }
            $prompt = mb_substr(preg_replace('/\s+/u', ' ', $prompt) ?? $prompt, 0, 1200);
            $negative = mb_substr(preg_replace('/\s+/u', ' ', $negative) ?? $negative, 0, 300);
            $summary = mb_substr(preg_replace('/\s+/u', ' ', $summary) ?? $summary, 0, 200);
            [$prompt, $negative] = $this->applyImagePromptRating($prompt, $negative, $rating);
            $prompt = mb_substr($prompt, 0, 1200);
            $negative = mb_substr($negative, 0, 300);
            if ($negative === '') {
                $negative = 'text, watermark, logo';
            }

            $usage = is_array($json['usage'] ?? null) ? $this->billing->normalizeUpstreamUsage($json['usage']) : null;
            if (! $usage || (($usage['input_tokens'] + $usage['output_tokens']) === 0)) {
                $usage = [
                    'input_tokens' => $this->billing->estimateMessagesTokens($modelMessages),
                    'cached_input_tokens' => 0,
                    'cache_write_tokens' => 0,
                    'output_tokens' => $this->billing->estimateTextTokens($compiledText),
                    'reasoning_tokens' => 0,
                    'usage_source' => 'estimated',
                ];
            } else {
                $usage['usage_source'] = 'upstream';
            }
            $billed = $this->billing->settleToken($billingRecord->id, $usage);
            $this->finishImagePromptCallLog(
                $callLog,
                'completed',
                (float) $callLogStartedAt,
                $callLogJson,
                $callLogContent,
                $callLogReasoning,
                null,
                $billed,
            );
            $callLog = null;

            return [
                'prompt' => $prompt,
                'negative' => $negative,
                'summary' => $summary,
                'style' => $style,
                'style_label' => self::IMAGE_PROMPT_STYLE_LABELS[$style] ?? $style,
                'rating' => $rating,
                'rating_label' => self::IMAGE_PROMPT_RATING_LABELS[$rating] ?? $rating,
                'compiler_model' => $model,
                'compiler_provider' => $connection->provider,
                'billing' => [
                    'points' => (int) $billed->rounded_points,
                    'coins' => (int) $billed->charged_coins,
                    'diamonds' => (int) $billed->charged_diamonds,
                    'tokens' => (int) $billed->total_tokens,
                    'usage_source' => $billed->usage_source,
                ],
            ];
        } catch (Throwable $e) {
            if ($callLog) {
                $this->finishImagePromptCallLog(
                    $callLog,
                    'failed',
                    (float) ($callLogStartedAt ?? microtime(true)),
                    $callLogJson,
                    $callLogContent,
                    $callLogReasoning,
                    $e->getMessage(),
                );
                $callLog = null;
            }
            if ($e instanceof BillingException) {
                throw $e;
            }
            $timedOut = $billingRecord && $httpStartedAt !== null && (
                microtime(true) >= $httpStartedAt + $timeoutSeconds - 0.5
                || preg_match('/cURL error 28|timed out|timeout/i', $e->getMessage())
            );
            $timeoutMessage = '模型请求超过 '.$timeoutSeconds.' 秒未完成，已中断（按输入 token + '.$this->billing->timeoutPenaltyPoints().' 积分计费）';
            if ($billingRecord) {
                try {
                    if ($timedOut) {
                        $this->billing->settleTimeout($billingRecord->id, [
                        'input_tokens' => $this->billing->estimateMessagesTokens($modelMessages),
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
            if ($e instanceof CreationException || $e instanceof ValidationException) {
                throw $e;
            }
            if ($timedOut) {
                throw new CreationException($timeoutMessage, 504);
            }
            throw new CreationException('生图提示词编译失败：'.mb_substr($e->getMessage(), 0, 500), 502);
        }
    }

    /**
     * 生图提示词编译的模型来源：
     * - 生图提示词设置开启“跟随当前模型”（默认）时，使用会话当前选择的对话连接与模型；
     * - 关闭时，固定使用后台配置的自定义对话连接与模型。
     *
     * @return array{connection: ApiConnection, model: string}
     */
    protected function resolveImagePromptTarget(ChatSession $session, ?int $tenantId): array
    {
        $setting = ImagePromptSetting::effectiveFor($tenantId);

        if ($setting->follow_chat_model) {
            $connection = $this->chatConnectionFor($session, $tenantId);
            if (! $connection || blank($connection->base_url)) {
                throw new CreationException('未配置可用的对话模型连接，无法编译生图提示词', 503);
            }

            $allowed = $this->activeConnections(ApiConnection::TYPE_CHAT, $tenantId)
                ->map(fn (ApiConnection $item): string => (string) ($item->default_model ?: 'gpt-4o-mini'))
                ->unique()
                ->values()
                ->all();
            $context = is_array($session->context) ? $session->context : [];
            $selected = trim((string) ($context['model'] ?? ''));
            if ($selected !== '' && in_array($selected, $allowed, true)) {
                return ['connection' => $connection, 'model' => $selected];
            }

            $fallback = trim((string) ($connection->default_model ?: 'gpt-4o-mini'));
            if ($allowed !== [] && ! in_array($fallback, $allowed, true)) {
                $fallback = (string) $allowed[0];
            }

            return ['connection' => $connection, 'model' => $fallback !== '' ? $fallback : 'gpt-4o-mini'];
        }

        $connection = $setting->api_connection_id
            ? ApiConnection::query()->with('apiProvider')->find($setting->api_connection_id)
            : null;
        if (! $connection
            || blank($connection->base_url)
            || $connection->model_type !== ApiConnection::TYPE_CHAT
            || $connection->status !== 'active'
            || $connection->apiProvider?->status !== 'active') {
            throw new CreationException('生图提示词编译的自定义对话模型连接不可用，请在后台「生图提示词设置」中重新选择服务商连接', 503);
        }

        $model = trim((string) ($setting->model ?: config('billing.image_prompt_model', 'deepseek-v4.1-flash')));
        if ($model === '') {
            throw new CreationException('生图提示词编译的自定义模型未配置，请在后台「生图提示词设置」中填写模型名称', 503);
        }

        return ['connection' => $connection, 'model' => $model];
    }

    /**
     * 兼容字符串、数组 content（[{"type":"text","text":"..."}]）与标量，
     * 统一提取上游 chat completion 的正文或 reasoning_content。
     */
    protected function extractImagePromptMessageText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            $text = '';
            foreach ($value as $part) {
                if (is_array($part)) {
                    $candidate = $part['text'] ?? ($part['content'] ?? null);
                    if (is_string($candidate)) {
                        $text .= $candidate;
                    } elseif (is_array($candidate)) {
                        $text .= $this->extractImagePromptMessageText($candidate);
                    }
                } elseif (is_scalar($part)) {
                    $text .= (string) $part;
                }
            }

            return $text;
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * 上游返回空正文时的可诊断错误：区分“思考阶段耗尽输出额度”“只有思考内容”和“真的没有内容”。
     */
    protected function emptyImagePromptContentMessage(string $finishReason, string $reasoning, int $maxTokens): string
    {
        $finishReason = trim($finishReason);
        if (trim($reasoning) !== '') {
            if ($finishReason === 'length') {
                return '提示词编译模型在思考阶段用完了输出额度（当前上限 '.$maxTokens.' tokens），没有生成正文；请重试、更换模型，或联系管理员调高生图提示词编译的输出上限';
            }

            return '提示词编译模型只返回了思考过程，没有生成正文'
                .($finishReason !== '' ? '（finish_reason: '.$finishReason.'）' : '')
                .'；请重试或更换模型';
        }

        return '提示词编译模型没有返回内容'
            .($finishReason !== '' ? '（finish_reason: '.$finishReason.'）' : '');
    }

    /**
     * 写入对话调试器的单次生图提示词编译记录；记录失败不得影响编译结果。
     *
     * @param  array<string, mixed>|null  $json
     */
    protected function finishImagePromptCallLog(
        ?ChatModelCallLog $log,
        string $status,
        float $startedAt,
        ?array $json,
        string $content,
        string $reasoning,
        ?string $error,
        ?object $billed = null,
    ): void {
        if (! $log) {
            return;
        }

        try {
            $finishReason = null;
            $usageTokens = 0;
            if (is_array($json)) {
                $rawFinish = $json['choices'][0]['finish_reason'] ?? null;
                $finishReason = is_scalar($rawFinish) ? (string) $rawFinish : null;
                if (is_array($json['usage'] ?? null)) {
                    $usage = $this->billing->normalizeUpstreamUsage($json['usage']);
                    $usageTokens = (int) $usage['input_tokens'] + (int) $usage['output_tokens'];
                }
            }

            $this->callLogger->finish($log, [
                'status' => $status,
                'latency_ms' => max(0, (int) round((microtime(true) - $startedAt) * 1000)),
                'total_tokens' => $billed ? (int) $billed->total_tokens : $usageTokens,
                'cost' => $billed && $billed->status === 'settled' ? (float) $billed->revenue_usd : null,
                'finish_reason' => $finishReason !== null && $finishReason !== '' ? mb_substr($finishReason, 0, 64) : null,
                'output_chars' => mb_strlen($content),
                'reasoning_chars' => mb_strlen($reasoning),
                'response_content' => $content !== '' ? $content : null,
                'response_reasoning' => $reasoning !== '' ? $reasoning : null,
                'error_message' => $error !== null && $error !== '' ? $error : null,
                'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('image_prompt.call_log_finish_failed', ['message' => $e->getMessage(), 'call_log_id' => $log->id]);
        }
    }

    /**
     * 目标消息当时的角色档案。角色卡有 MVU 初始变量，或会话已经累积出状态时才会返回内容。
     */
    protected function imagePromptCharacterDossier(ChatSession $session, ChatMessage $message): string
    {
        $mvu = app(MvuService::class);
        $history = $session->messages()
            ->where('id', '<=', $message->id)
            ->orderBy('id')
            ->get();
        $state = $mvu->replaySession($session, $history)['state'];
        if ($mvu->promptState($state) === []) {
            return '';
        }

        $text = $mvu->formatPromptState($state);
        if (mb_strlen($text) > 2500) {
            $text = mb_substr($text, 0, 2500).'…';
        }

        return $text;
    }

    protected function imagePromptSystemPrompt(?string $rating = null): string
    {
        $rating = $this->normalizeImagePromptRating($rating ?? self::IMAGE_PROMPT_RATING);
        $assembled = $this->assembleImagePromptRulePacks();
        $lock = "══ 本次固定尺度 ══\n"
            .'本次编译固定为 '.self::IMAGE_PROMPT_RATING_LABELS[$rating].'（rating="'.$rating.'"）。'
            .self::IMAGE_PROMPT_RATINGS[$rating]
            ."segments[0].rating 必须等于 \"{$rating}\"，不得自行改档。未成年人、年龄不明或看似未成年时仍必须输出清水 sfw。";

        return trim($assembled."\n\n".$lock);
    }

    /**
     * 按预设提交顺序组装：prefix → 当前规则 → suffix → 本服务约定。
     */
    protected function assembleImagePromptRulePacks(): string
    {
        $dir = resource_path('prompts/image');
        $manifestPath = $dir.DIRECTORY_SEPARATOR.'manifest.json';
        if (! is_file($manifestPath)) {
            throw new CreationException('生图提示词清单不存在', 500);
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            throw new CreationException('生图提示词清单无法解析', 500);
        }

        $rule = strtolower(trim(self::IMAGE_PROMPT_RULE));
        if (! in_array($rule, ['auto', '1p'], true)) {
            $rule = 'auto';
        }

        $parts = [];
        foreach (($manifest['assemble'] ?? ['prefix', 'rule', 'suffix', 'service']) as $slot) {
            if ($slot === 'rule') {
                $file = $manifest['files']['rule'][$rule] ?? null;
                $chunk = $this->readImagePromptFile($dir, is_string($file) ? $file : '');
                if ($chunk !== '') {
                    $parts[] = $chunk;
                }
                continue;
            }
            $files = $manifest['files'][$slot] ?? [];
            if (is_string($files)) {
                $files = [$files];
            }
            if (! is_array($files)) {
                continue;
            }
            foreach ($files as $file) {
                $chunk = $this->readImagePromptFile($dir, is_string($file) ? $file : '');
                if ($chunk !== '') {
                    $parts[] = $chunk;
                }
            }
        }

        if ($parts === []) {
            throw new CreationException('生图提示词文件为空', 500);
        }

        return implode("\n\n", $parts);
    }

    protected function readImagePromptFile(string $dir, string $file): string
    {
        $file = trim($file);
        if ($file === '' || str_contains($file, '..') || str_contains($file, '/') || str_contains($file, '\\')) {
            return '';
        }
        $path = $dir.DIRECTORY_SEPARATOR.$file;
        if (! is_file($path)) {
            throw new CreationException('生图提示词文件不存在：'.$file, 500);
        }

        return trim((string) file_get_contents($path));
    }

    protected function normalizeImagePromptRating(string $rating): string
    {
        $rating = strtolower(trim($rating));
        $aliases = [
            'sfw' => 'sfw',
            'safe' => 'sfw',
            'general' => 'sfw',
            '清水' => 'sfw',
            'sensitive' => 'sensitive',
            'r' => 'sensitive',
            'r18' => 'sensitive',
            'explicit' => 'explicit',
            'x' => 'explicit',
            'nsfw' => 'explicit',
        ];
        $resolved = $aliases[$rating] ?? self::IMAGE_PROMPT_RATING;

        return array_key_exists($resolved, self::IMAGE_PROMPT_RATINGS) ? $resolved : 'sfw';
    }

    /**
     * @return array{0:string,1:string}
     */
    protected function applyImagePromptRating(string $prompt, string $negative, string $rating): array
    {
        $rating = $this->normalizeImagePromptRating($rating);
        $prompt = $this->stripImagePromptRatingTags($prompt);
        $prefix = match ($rating) {
            'sensitive' => 'rating:sensitive',
            'explicit' => 'nsfw, rating:explicit',
            default => 'sfw',
        };
        $prompt = $prompt === '' ? $prefix : $prefix.', '.$prompt;

        $required = match ($rating) {
            'sensitive' => 'nipples, exposed nipples, pussy, penis, uncensored, explicit',
            'explicit' => 'censored, mosaic censoring, bar censor',
            default => 'nipples, pussy, penis',
        };
        $negative = $this->mergeImagePromptNegatives([$negative, $required]);

        return [$prompt, $negative];
    }

    protected function stripImagePromptRatingTags(string $prompt): string
    {
        $kept = [];
        foreach ($this->splitImagePromptTags($prompt) as $tag) {
            $normalized = mb_strtolower(trim($tag));
            if (in_array($normalized, ['sfw', 'nsfw', 'rating:sfw', 'rating:sensitive', 'rating:explicit'], true)) {
                continue;
            }
            $kept[] = $tag;
        }

        return implode(', ', $kept);
    }

    /**
     * 把模型 JSON 归一成前端仍在使用的 prompt / negative / summary。
     * 兼容旧字段，也兼容 shouldDraw + segments 分镜结构。
     *
     * @param  array<string, mixed>  $parsed
     * @return array{prompt:string,negative:string,summary:string}|null
     */
    protected function normalizeCompiledImagePrompt(array $parsed, string $story): ?array
    {
        $legacyPrompt = trim((string) ($parsed['prompt'] ?? ''));
        if ($legacyPrompt !== '') {
            return [
                'prompt' => $legacyPrompt,
                'negative' => trim((string) ($parsed['negative'] ?? '')),
                'summary' => trim((string) ($parsed['summary'] ?? '')),
            ];
        }

        $segments = $this->imagePromptSegments($parsed);
        if ($segments === []) {
            return null;
        }
        $segment = $this->pickImagePromptSegment($segments, $story);
        if ($segment === null) {
            return null;
        }

        $assembled = $this->assembleImagePromptFromSegment($segment, $parsed);

        return trim($assembled['prompt']) !== '' ? $assembled : null;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return list<array<string, mixed>>
     */
    protected function imagePromptSegments(array $parsed): array
    {
        $raw = $parsed['segments'] ?? null;
        $segments = [];
        if (is_array($raw)) {
            $items = array_is_list($raw) ? $raw : [$raw];
            foreach ($items as $item) {
                if (is_array($item) && $this->imagePromptSegmentIsUsable($item)) {
                    $segments[] = $item;
                }
            }
        }
        if ($segments === [] && $this->imagePromptSegmentIsUsable($parsed)) {
            $segments[] = $parsed;
        }

        return $segments;
    }

    /**
     * @param  array<string, mixed>  $segment
     */
    protected function imagePromptSegmentIsUsable(array $segment): bool
    {
        if (trim((string) ($segment['scene'] ?? '')) !== '') {
            return true;
        }
        $characters = $segment['characters'] ?? null;
        if (! is_array($characters)) {
            return false;
        }
        foreach ($characters as $character) {
            if (is_array($character) && $this->compileImagePromptCharacter($character) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @return array<string, mixed>|null
     */
    protected function pickImagePromptSegment(array $segments, string $story): ?array
    {
        $story = trim($story);
        $best = $segments[0] ?? null;
        $bestLen = 0;
        foreach ($segments as $segment) {
            $anchor = $this->imagePromptAnchorText($segment);
            if ($anchor === '' || $story === '') {
                continue;
            }
            if (mb_strpos($story, $anchor) !== false && mb_strlen($anchor) > $bestLen) {
                $best = $segment;
                $bestLen = mb_strlen($anchor);
            }
        }

        return is_array($best) ? $best : null;
    }

    /**
     * @param  array<string, mixed>  $segment
     */
    protected function imagePromptAnchorText(array $segment): string
    {
        $anchor = $segment['anchor'] ?? '';
        if (is_array($anchor)) {
            return trim((string) ($anchor['text'] ?? ''));
        }

        return is_string($anchor) ? trim($anchor) : '';
    }

    /**
     * @param  array<string, mixed>  $segment
     * @param  array<string, mixed>  $parsed
     * @return array{prompt:string,negative:string,summary:string}
     */
    protected function assembleImagePromptFromSegment(array $segment, array $parsed): array
    {
        $scene = $this->normalizeImagePromptTags((string) ($segment['scene'] ?? ''));
        $characterPrompts = [];
        $negativeChunks = [(string) ($segment['negative'] ?? '')];
        $characters = $segment['characters'] ?? [];
        if (is_array($characters)) {
            foreach ($characters as $character) {
                if (! is_array($character)) {
                    continue;
                }
                $compiled = $this->compileImagePromptCharacter($character);
                if ($compiled !== '') {
                    $characterPrompts[] = $compiled;
                }
                $uc = trim((string) ($character['uc'] ?? ''));
                if ($uc !== '') {
                    $negativeChunks[] = $uc;
                }
            }
        }

        if ($characterPrompts === []) {
            $prompt = $scene;
        } elseif (count($characterPrompts) === 1) {
            $prompt = $this->joinImagePromptTags([$scene, $characterPrompts[0]]);
        } else {
            $prompt = $scene === ''
                ? implode(' | ', $characterPrompts)
                : $scene.' | '.implode(' | ', $characterPrompts);
        }

        $summary = trim((string) ($segment['label'] ?? ''));
        if ($summary === '') {
            $summary = trim((string) ($parsed['summary'] ?? ''));
        }
        if ($summary === '') {
            $summary = trim((string) ($parsed['reason'] ?? ''));
        }

        return [
            'prompt' => $prompt,
            'negative' => $this->mergeImagePromptNegatives($negativeChunks),
            'summary' => $summary,
        ];
    }

    /**
     * @param  array<string, mixed>  $character
     */
    protected function compileImagePromptCharacter(array $character): string
    {
        $parts = [];
        foreach (['name_tag', 'base', 'outfit'] as $key) {
            $value = $this->normalizeImagePromptTags((string) ($character[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $value;
            }
        }
        $visible = $character['visible_tags'] ?? null;
        if (is_array($visible)) {
            $visible = implode(', ', array_map(static fn ($tag): string => is_scalar($tag) ? (string) $tag : '', $visible));
        }
        $visible = $this->normalizeImagePromptTags(is_string($visible) || is_numeric($visible) ? (string) $visible : '');
        if ($visible !== '') {
            $parts[] = $visible;
        }
        $viewTags = $this->imagePromptViewTags((string) ($character['view'] ?? ''));
        if ($viewTags !== '') {
            $parts[] = $viewTags;
        }
        $action = $this->normalizeImagePromptTags((string) ($character['action'] ?? ''));
        if ($action !== '') {
            $parts[] = $action;
        }

        return $this->joinImagePromptTags($parts);
    }

    protected function imagePromptViewTags(string $view): string
    {
        return match (strtolower(trim($view))) {
            'rear_only' => 'from behind',
            'shoulder' => 'over-the-shoulder shot',
            'head_out' => 'head out of frame',
            'hands' => 'hands focus',
            'feet' => 'feet focus',
            'turning' => 'looking back',
            default => '',
        };
    }

    protected function normalizeImagePromptTags(string $text): string
    {
        $text = preg_replace('/\b(?:source|target|mutual)#/iu', '', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text, " \t,");
    }

    /**
     * @param  list<string>  $chunks
     */
    protected function joinImagePromptTags(array $chunks): string
    {
        $parts = [];
        foreach ($chunks as $chunk) {
            $chunk = $this->normalizeImagePromptTags($chunk);
            if ($chunk !== '') {
                $parts[] = $chunk;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param  list<string>  $chunks
     */
    protected function mergeImagePromptNegatives(array $chunks): string
    {
        $seen = [];
        $tags = [];
        foreach ($chunks as $chunk) {
            foreach ($this->splitImagePromptTags($this->normalizeImagePromptTags($chunk)) as $tag) {
                $key = mb_strtolower($tag);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $tags[] = $tag;
            }
        }

        return implode(', ', $tags);
    }

    /**
     * @return list<string>
     */
    protected function splitImagePromptTags(string $text): array
    {
        $tags = [];
        $current = '';
        $inWeight = false;
        $length = mb_strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($text, $i, 1);
            if ($char === ':' && $i + 1 < $length && mb_substr($text, $i + 1, 1) === ':') {
                $inWeight = ! $inWeight;
                $current .= '::';
                $i++;
                continue;
            }
            if ($char === ',' && ! $inWeight) {
                $tag = trim($current);
                if ($tag !== '') {
                    $tags[] = $tag;
                }
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $tag = trim($current);
        if ($tag !== '') {
            $tags[] = $tag;
        }

        return $tags;
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    protected function looksLikeImagePromptJson(array $decoded): bool
    {
        if (trim((string) ($decoded['prompt'] ?? '')) !== '') {
            return true;
        }
        if (array_key_exists('shouldDraw', $decoded) || isset($decoded['segments'])) {
            return true;
        }

        return $this->imagePromptSegmentIsUsable($decoded);
    }


    protected function decodeImagePromptJson(string $content): ?array
    {
        $raw = ltrim(trim($content), "\xEF\xBB\xBF");
        // 去掉任意位置的 Markdown 代码块标记；不把代码块之外的解释文字一起丢给 json_decode。
        $plain = preg_replace('/```(?:json)?/i', '', $raw) ?? $raw;
        $candidates = [$raw, trim($plain)];

        // 按括号配对提取完整 JSON 对象，兼容 JSON 前后夹带解释或有多个对象的情况。
        $length = strlen($plain);
        for ($i = 0; $i < $length; $i++) {
            if ($plain[$i] !== '{') {
                continue;
            }
            $depth = 0;
            $inString = false;
            $escaped = false;
            for ($j = $i; $j < $length; $j++) {
                $char = $plain[$j];
                if ($inString) {
                    if ($escaped) {
                        $escaped = false;
                    } elseif ($char === '\\') {
                        $escaped = true;
                    } elseif ($char === '"') {
                        $inString = false;
                    }
                    continue;
                }
                if ($char === '"') {
                    $inString = true;
                } elseif ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $candidates[] = substr($plain, $i, $j - $i + 1);
                        $i = $j;
                        break;
                    }
                }
            }
        }

        $fallback = null;
        foreach (array_unique($candidates) as $candidate) {
            $decoded = $this->decodeJsonCandidate($candidate);
            if (! is_array($decoded)) {
                continue;
            }
            if ($this->looksLikeImagePromptJson($decoded)) {
                return $decoded;
            }
            $fallback ??= $decoded;
        }

        return $fallback;
    }

    /**
     * 严格 json_decode 失败后，修复 LLM 常见的两种格式瑕疵再试：
     * 闭合括号前的尾逗号、字符串内部的裸换行 / 制表符等控制字符。
     */
    protected function decodeJsonCandidate(string $candidate): ?array
    {
        $candidate = trim($candidate);
        $decoded = json_decode($candidate, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $repaired = preg_replace('/,\s*([}\]])/s', '$1', $candidate) ?? $candidate;
        $repaired = $this->escapeControlCharsInJsonStrings($repaired);
        $decoded = json_decode($repaired, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** 只转义 JSON 字符串内部的裸控制字符，不触碰字符串外的结构。 */
    protected function escapeControlCharsInJsonStrings(string $json): string
    {
        $out = '';
        $inString = false;
        $escaped = false;
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                    $out .= $char;
                } elseif ($char === '\\') {
                    $escaped = true;
                    $out .= $char;
                } elseif ($char === '"') {
                    $inString = false;
                    $out .= $char;
                } elseif (ord($char) < 0x20) {
                    $out .= match ($char) {
                        "\n" => '\n',
                        "\r" => '\r',
                        "\t" => '\t',
                        default => sprintf('\u%04x', ord($char)),
                    };
                } else {
                    $out .= $char;
                }
            } else {
                if ($char === '"') {
                    $inString = true;
                }
                $out .= $char;
            }
        }

        return $out;
    }

    /** 生图：使用指定或自动编译的提示词调用当前可用的生图模型连接。 */
    public function generateImage(
        ChatSession $session,
        ChatMessage $message,
        array $data,
        ?int $tenantId,
    ): MessageCreation {
        $source = app(MvuService::class)->messageBody($message);
        $hash = hash('sha256', $source);
        $tenant = $this->tenantFor($session, $tenantId);
        [$connection, $model] = $this->resolveMediaTarget(
            self::TYPE_IMAGE,
            isset($data['model']) ? (string) $data['model'] : null,
            $tenant,
        );
        $media = $this->media->using($connection);

        if (! $media->configured()) {
            throw new CreationException(
                $connection
                    ? '当前生图模型连接未配置 API Key，无法生成图片'
                    : '未配置 MINIMAX_API_KEY，无法生成图片',
                503,
            );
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
        $negative = trim((string) ($data['negative_prompt'] ?? ''));
        $compiled = (bool) ($data['prompt_compiled'] ?? false);
        $style = (string) ($data['style'] ?? 'auto');
        if (! array_key_exists($style, self::IMAGE_PROMPT_STYLES)) {
            $style = 'auto';
        }
        if ($prompt === '') {
            $compiledResult = $this->compileImagePrompt($session, $message, [
                'style' => (string) ($data['style'] ?? 'auto'),
            ], $tenantId);
            $prompt = $compiledResult['prompt'];
            $negative = $negative !== '' ? $negative : $compiledResult['negative'];
            $compiled = true;
        }
        if ($prompt === '') {
            throw ValidationException::withMessages(['prompt' => ['这条回复没有可用于生成图片的内容']]);
        }
        $prompt = mb_substr($prompt, 0, 1200);
        $negative = mb_substr($negative, 0, 400);
        $finalPrompt = trim($prompt.($negative !== '' ? "\nAvoid: ".$negative : ''));
        $finalPrompt = mb_substr($finalPrompt, 0, 1500);
        $optimizer = array_key_exists('prompt_optimizer', $data)
            ? (bool) $data['prompt_optimizer']
            : ! $compiled;

        $creation = $this->createPending($session, $message, self::TYPE_IMAGE, [
            'prompt' => $prompt,
            'negative_prompt' => $negative !== '' ? $negative : null,
            'generation_prompt' => $finalPrompt,
            'compiled' => $compiled,
            'model' => $model,
            'aspect_ratio' => $aspect,
            'n' => $count,
            'prompt_optimizer' => $optimizer,
            'style' => $style,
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
            $result = null;
            $files = [];
            $attempts = 2;
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                try {
                    $result = $media->generateImages($finalPrompt, $model, $aspect, $count, $optimizer);
                    $files = is_array($result['files'] ?? null) ? $result['files'] : [];
                    if ($files !== []) {
                        break;
                    }
                    $failure = new \RuntimeException('图像接口没有返回图片');
                } catch (Throwable $e) {
                    $failure = $e;
                }
                if ($attempt >= $attempts || ! $this->isRetryableImageFailure($failure)) {
                    throw $failure;
                }
                // 上游偶发 RPC 超时 / 空结果，短暂等待后自动重试一次，避免用户手动再点一次。
                usleep(800 * 1000);
            }
            if ($result === null || $files === []) {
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
                    'negative_prompt' => $negative !== '' ? $negative : null,
                    'compiled' => $compiled,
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

    /**
     * 生图上游偶发失败的自动重试判定：
     * 只对超时 / 空结果 / 下载等临时错误重试；余额、鉴权、参数等确定性错误不重试。
     */
    protected function isRetryableImageFailure(Throwable $e): bool
    {
        $message = $e->getMessage();
        if (preg_match('/余额不足|鉴权|未配置|参数错误|不支持|违规|敏感|invalid/i', $message)) {
            return false;
        }

        return (bool) preg_match(
            '/没有返回图片|下载失败|下载内容为空|返回异常|无法连接|连接.*(失败|超时)|timeout|timed out|请求超时|cURL error|HTTP 5\d\d|rpc timeout|rate limit|too many requests/i',
            $message,
        );
    }

    /** 语音：把这一条角色回复转成语音，调用当前可用的 TTS模型连接。 */
    public function generateVoice(
        ChatSession $session,
        ChatMessage $message,
        array $data,
        ?int $tenantId,
    ): MessageCreation {
        $source = app(MvuService::class)->messageBody($message);
        $hash = hash('sha256', $source);
        $tenant = $this->tenantFor($session, $tenantId);
        [$connection, $model] = $this->resolveMediaTarget(
            ApiConnection::TYPE_TTS,
            isset($data['model']) ? (string) $data['model'] : null,
            $tenant,
        );
        $media = $this->media->using($connection);

        if (! $media->configured()) {
            throw new CreationException(
                $connection
                    ? '当前 TTS模型连接未配置 API Key，无法生成语音'
                    : '未配置 MINIMAX_API_KEY，无法生成语音',
                503,
            );
        }

        $voiceId = $media->resolveVoiceId(isset($data['voice_id']) ? (string) $data['voice_id'] : null);
        if ($voiceId === null) {
            throw ValidationException::withMessages(['voice_id' => ['所选音色不可用']]);
        }
        $voiceName = $media->voiceName($voiceId);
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
            && $bound->apiProvider?->status === 'active'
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
