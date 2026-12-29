<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\CreationException;
use App\Exceptions\BillingException;
use App\Http\Resources\Api\V1\MessageCreationResource;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\MessageCreationService;
use App\Services\MiniMaxMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 针对单条角色回复（assistant 消息）的 AI 创作操作：
 *   翻译 → 译文留存并挂在消息下
 *   生图 → 生成图片并挂在消息下
 *   语音 → 生成语音并挂在消息下
 * 复制是纯前端操作，不落库。
 */
class MessageCreationController extends ApiController
{
    public function __construct(protected MessageCreationService $creations) {}

    public function translate(int $chat, int $message, Request $request): JsonResponse
    {
        $session = $this->session($chat);
        $source = $this->assistantMessage($session, $message);
        $data = $request->validate([
            'target_lang' => ['nullable', 'string', Rule::in(array_keys(MessageCreationService::TARGET_LANGUAGES))],
            'refresh' => ['nullable', 'boolean'],
        ]);

        return $this->run(
            fn () => $this->creations->translate(
                $session,
                $source,
                $data['target_lang'] ?? null,
                (bool) ($data['refresh'] ?? false),
                $this->tenantId(),
            ),
            '翻译完成',
        );
    }

    public function generateImage(int $chat, int $message, Request $request): JsonResponse
    {
        $session = $this->session($chat);
        $source = $this->assistantMessage($session, $message);
        $data = $request->validate([
            'prompt' => ['nullable', 'string', 'max:1500'],
            'model' => ['nullable', 'string', 'max:128'],
            'aspect_ratio' => ['nullable', 'string', Rule::in(MiniMaxMediaService::ASPECT_RATIOS)],
            'n' => ['nullable', 'integer', 'min:1', 'max:4'],
            'prompt_optimizer' => ['nullable', 'boolean'],
            'negative_prompt' => ['nullable', 'string', 'max:1000'],
            'prompt_compiled' => ['nullable', 'boolean'],
            'style' => ['nullable', 'string', Rule::in(array_keys(MessageCreationService::IMAGE_PROMPT_STYLES))],
        ]);

        return $this->run(
            fn () => $this->creations->generateImage($session, $source, $data, $this->tenantId()),
            '图片已生成',
        );
    }

    /** 生图提示词编译：读取角色回复 + 上下文 + 角色外观设定，单独调用文本模型产出提示词（独立 token 计费）。 */
    public function compileImagePrompt(int $chat, int $message, Request $request): JsonResponse
    {
        $session = $this->session($chat);
        $source = $this->assistantMessage($session, $message);
        $data = $request->validate([
            'style' => ['nullable', 'string', Rule::in(array_keys(MessageCreationService::IMAGE_PROMPT_STYLES))],
            'hint' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            return $this->success(
                $this->creations->compileImagePrompt($session, $source, $data, $this->tenantId()),
                '生图提示词已编译',
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (BillingException $e) {
            return $this->fail($e->getMessage(), $e->status);
        } catch (CreationException $e) {
            return $this->fail($e->getMessage(), $e->status);
        } catch (Throwable $e) {
            return $this->fail(mb_substr($e->getMessage(), 0, 1000), 502);
        }
    }

    public function generateVoice(int $chat, int $message, Request $request): JsonResponse
    {
        $session = $this->session($chat);
        $source = $this->assistantMessage($session, $message);
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:2000'],
            'voice_id' => ['nullable', 'string', 'max:128'],
            'model' => ['nullable', 'string', 'max:128'],
            'speed' => ['nullable', 'numeric', 'min:0.5', 'max:2'],
            'volume' => ['nullable', 'numeric', 'min:0.1', 'max:10'],
            'pitch' => ['nullable', 'integer', 'min:-12', 'max:12'],
            'format' => ['nullable', 'string', Rule::in(['mp3', 'wav', 'flac'])],
            'refresh' => ['nullable', 'boolean'],
        ]);

        return $this->run(
            fn () => $this->creations->generateVoice($session, $source, $data, $this->tenantId()),
            '语音已生成',
        );
    }

    protected function session(int $chat): ChatSession
    {
        // 消息级 AI 创作会把费用记到会话所有者，普通对话接口必须拒绝管理员操作他人会话。
        return $this->scopedQuery(ChatSession::class, true)
            ->where('user_id', $this->user()->id)
            ->findOrFail($chat);
    }

    protected function assistantMessage(ChatSession $session, int $message): ChatMessage
    {
        $model = $session->messages()->whereKey($message)->firstOrFail();
        if ($model->role !== 'assistant') {
            throw ValidationException::withMessages(['message' => ['只能针对角色回复执行此操作']]);
        }

        return $model;
    }

    protected function run(callable $callback, string $message): JsonResponse
    {
        try {
            $creation = $callback();

            return $this->success(
                new MessageCreationResource($creation),
                $message,
                $creation->wasRecentlyCreated ? 201 : 200,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (BillingException $e) {
            return $this->fail($e->getMessage(), $e->status);
        } catch (CreationException $e) {
            return $this->fail($e->getMessage(), $e->status);
        } catch (Throwable $e) {
            return $this->fail(mb_substr($e->getMessage(), 0, 1000), 502);
        }
    }
}
