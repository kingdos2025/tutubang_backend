<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\TaskProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户偏好（/profile/settings 的真实持久化）：
 * 存在 users.preferences JSON 列，读取时与默认值合并，PUT 支持部分更新。
 */
class PreferenceController extends ApiController
{
    public const DEFAULTS = [
        'language' => 'zh-CN',
        'theme' => 'dark',
        'background_effects' => true,
        'show_nsfw' => false,
        'haptic_feedback' => true,
        'push_notifications' => false,
        'persona_name' => '',
        'persona_description' => '',
    ];

    public function show(): JsonResponse
    {
        return $this->success($this->merged());
    }

    public function update(Request $request, TaskProgressService $tasks): JsonResponse
    {
        $before = $this->merged();
        $data = $request->validate([
            'language' => 'sometimes|string|in:zh-CN,zh-TW,en',
            'theme' => 'sometimes|string|in:dark,system',
            'background_effects' => 'sometimes|boolean',
            'show_nsfw' => 'sometimes|boolean',
            'haptic_feedback' => 'sometimes|boolean',
            'push_notifications' => 'sometimes|boolean',
            'persona_name' => 'sometimes|nullable|string|max:64',
            'persona_description' => 'sometimes|nullable|string|max:4000',
        ]);

        $merged = array_merge($before, $data);
        $user = $this->user();
        $user->forceFill(['preferences' => $merged])->save();
        if (array_key_exists('push_notifications', $data) && $data['push_notifications'] && empty($before['push_notifications'])) {
            $tasks->bump($user, 'telegram', 1);
        }

        return $this->success($merged, '偏好已保存');
    }

    /** @return array<string, mixed> */
    protected function merged(): array
    {
        $saved = $this->user()->preferences;
        if (is_string($saved)) {
            $decoded = json_decode($saved, true);
            $saved = is_array($decoded) ? $decoded : [];
        }

        return array_merge(self::DEFAULTS, is_array($saved) ? $saved : []);
    }
}
