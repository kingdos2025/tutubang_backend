<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ImageGeneration;
use App\Models\MessageCreation;
use App\Models\VoiceGeneration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 客户端「解锁成就」：汇总当前用户生成过的全部图片与语音（按生成时间倒序）。
 *
 * 数据来源：
 *  - message_creations：新版角色回复级 AI 创作（带角色 / 会话上下文，可跳回原对话）
 *  - image_generations / voice_generations：旧版独立生成记录（兼容保留）
 */
class AchievementController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user();
        $type = $request->query('type');
        if (! in_array($type, ['image', 'voice'], true)) {
            $type = null;
        }

        $items = collect();

        if ($type === null || $type === 'image' || $type === 'voice') {
            $creations = MessageCreation::query()
                ->with(['session:id,character_id,title', 'session.character:id,name,avatar_url,cover_url'])
                ->where('user_id', $user->id)
                ->whereIn('type', ['image', 'voice'])
                ->where('status', 'completed')
                ->when($type, fn ($query) => $query->where('type', $type))
                ->orderByDesc('id')
                ->get();

            foreach ($creations as $creation) {
                $session = $creation->session;
                $character = $session?->character;
                $items->push([
                    'key' => 'creation-'.$creation->id,
                    'id' => $creation->id,
                    'origin' => 'message',
                    'type' => $creation->type,
                    'created_at' => optional($creation->created_at)->toISOString(),
                    'message_id' => $creation->chat_message_id,
                    'session_id' => $creation->chat_session_id,
                    'character_id' => $session?->character_id,
                    'character_name' => $character?->name,
                    'character_avatar' => $character?->avatar_url ?: $character?->cover_url,
                    'session_title' => $session?->title,
                    'source_text' => mb_substr((string) $creation->source_text, 0, 600),
                    'model' => $creation->model,
                    'result' => $creation->result ?: [],
                    'params' => $creation->params ?: [],
                ]);
            }
        }

        if ($type === null || $type === 'image') {
            $legacyImages = ImageGeneration::query()
                ->where('user_id', $user->id)
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->get();

            foreach ($legacyImages as $image) {
                $files = is_array($image->files) ? $image->files : [];
                $items->push([
                    'key' => 'legacy-image-'.$image->id,
                    'id' => $image->id,
                    'origin' => 'legacy',
                    'type' => 'image',
                    'created_at' => optional($image->created_at)->toISOString(),
                    'message_id' => null,
                    'session_id' => null,
                    'character_id' => null,
                    'character_name' => null,
                    'character_avatar' => null,
                    'session_title' => null,
                    'source_text' => mb_substr((string) $image->prompt, 0, 600),
                    'model' => $image->model,
                    'result' => [
                        'files' => $files,
                        'urls' => array_map(fn (string $file): string => '/api/v1/media/images/'.$file, $files),
                        'aspect_ratio' => $image->aspect_ratio,
                        'prompt' => $image->prompt,
                    ],
                    'params' => [
                        'aspect_ratio' => $image->aspect_ratio,
                        'n' => (int) $image->n,
                        'prompt_optimizer' => (bool) $image->prompt_optimizer,
                    ],
                ]);
            }
        }

        if ($type === null || $type === 'voice') {
            $legacyVoices = VoiceGeneration::query()
                ->where('user_id', $user->id)
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->get();

            foreach ($legacyVoices as $voice) {
                $items->push([
                    'key' => 'legacy-voice-'.$voice->id,
                    'id' => $voice->id,
                    'origin' => 'legacy',
                    'type' => 'voice',
                    'created_at' => optional($voice->created_at)->toISOString(),
                    'message_id' => null,
                    'session_id' => null,
                    'character_id' => null,
                    'character_name' => null,
                    'character_avatar' => null,
                    'session_title' => null,
                    'source_text' => mb_substr((string) $voice->text, 0, 600),
                    'model' => $voice->model,
                    'result' => [
                        'file' => $voice->file_path,
                        'url' => $voice->file_path ? '/api/v1/media/voices/'.$voice->file_path : null,
                        'voice_id' => $voice->voice_id,
                        'voice_name' => $voice->voice_name,
                        'format' => $voice->format,
                        'file_size' => $voice->file_size,
                        'duration_ms' => $voice->duration_ms,
                    ],
                    'params' => [
                        'text' => $voice->text,
                        'voice_id' => $voice->voice_id,
                        'speed' => (float) $voice->speed,
                        'volume' => (float) $voice->volume,
                        'pitch' => (int) $voice->pitch,
                        'format' => $voice->format,
                    ],
                ]);
            }
        }

        $items = $items
            ->sortByDesc(fn (array $item): string => ((string) ($item['created_at'] ?? '')).'|'.(string) $item['key'])
            ->values();

        return $this->success([
            'items' => $items,
            'counts' => [
                'all' => $items->count(),
                'image' => $items->where('type', 'image')->count(),
                'voice' => $items->where('type', 'voice')->count(),
            ],
        ]);
    }
}
