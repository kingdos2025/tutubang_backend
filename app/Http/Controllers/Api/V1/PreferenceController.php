<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\PersonaService;
use App\Services\TaskProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 用户偏好（/profile/settings 的真实持久化）：
 * 存在 users.preferences JSON 列，读取时与默认值合并，PUT 支持部分更新。
 *
 * 多人设（2026-12-20）：
 *   personas: [{id, name, description}] + active_persona_id（新会话默认人设）
 *   persona_name / persona_description 保留为当前默认人设的兼容镜像；
 *   升级前只有单条 persona_name/description 的账号会被 PersonaService 自动视为一个人设。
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
        'personas' => [],
        'active_persona_id' => null,
    ];

    public function show(PersonaService $personas): JsonResponse
    {
        return $this->success($this->merged($personas));
    }

    public function update(Request $request, TaskProgressService $tasks, PersonaService $personas): JsonResponse
    {
        $before = $this->merged($personas);
        $data = $request->validate([
            'language' => 'sometimes|string|in:zh-CN,zh-TW,en',
            'theme' => 'sometimes|string|in:dark,system',
            'background_effects' => 'sometimes|boolean',
            'show_nsfw' => 'sometimes|boolean',
            'haptic_feedback' => 'sometimes|boolean',
            'push_notifications' => 'sometimes|boolean',
            'persona_name' => 'sometimes|nullable|string|max:64',
            'persona_description' => 'sometimes|nullable|string|max:4000',
            'personas' => ['sometimes', 'nullable', 'array', 'max:'.PersonaService::MAX_PERSONAS],
            'personas.*.id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'personas.*.name' => ['required', 'string', 'max:64'],
            'personas.*.description' => ['nullable', 'string', 'max:4000'],
            'active_persona_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        $saved = $this->savedPreferences();
        $state = $personas->state($saved);
        $list = $state['personas'];
        $activeId = $state['active_persona_id'];

        $hasList = array_key_exists('personas', $data);
        $hasActive = array_key_exists('active_persona_id', $data);
        // 新版提交完整 personas 列表时以列表为准（忽略可能同时出现的旧镜像字段）；
        // 旧客户端只提交 persona_name/description 时同步更新当前默认人设。
        $hasLegacy = ! $hasList && (
            array_key_exists('persona_name', $data) || array_key_exists('persona_description', $data)
        );

        if ($hasList) {
            $list = $personas->sanitize(is_array($data['personas'] ?? null) ? $data['personas'] : []);
        }

        if ($hasActive) {
            $requested = trim((string) ($data['active_persona_id'] ?? ''));
            if ($requested !== '' && ! in_array($requested, array_column($list, 'id'), true)) {
                throw ValidationException::withMessages(['active_persona_id' => ['所选默认人设不存在，请刷新后重试']]);
            }
            $activeId = $requested !== '' ? $requested : ($list[0]['id'] ?? null);
        } elseif ($hasList) {
            if ($activeId === null || ! in_array($activeId, array_column($list, 'id'), true)) {
                $activeId = $list[0]['id'] ?? null;
            }
        }

        if ($hasLegacy) {
            if ($list !== []) {
                $targetId = $activeId ?? ($list[0]['id'] ?? null);
                $targetIndex = null;
                foreach ($list as $index => $persona) {
                    if ($persona['id'] === $targetId) {
                        $targetIndex = $index;
                        break;
                    }
                }
                if ($targetIndex !== null) {
                    $nextName = array_key_exists('persona_name', $data)
                        ? trim((string) ($data['persona_name'] ?? ''))
                        : $list[$targetIndex]['name'];
                    $nextDescription = array_key_exists('persona_description', $data)
                        ? trim((string) ($data['persona_description'] ?? ''))
                        : $list[$targetIndex]['description'];
                    if ($nextName === '' && $nextDescription === '') {
                        // 旧接口把当前默认人设清空 → 移除该人设
                        array_splice($list, $targetIndex, 1);
                        $activeId = $list[0]['id'] ?? null;
                    } else {
                        $list[$targetIndex]['name'] = mb_substr($nextName, 0, PersonaService::NAME_MAX);
                        $list[$targetIndex]['description'] = mb_substr($nextDescription, 0, PersonaService::DESCRIPTION_MAX);
                    }
                }
            } else {
                $legacyName = trim((string) ($data['persona_name'] ?? ($saved['persona_name'] ?? '')));
                $legacyDescription = trim((string) ($data['persona_description'] ?? ($saved['persona_description'] ?? '')));
                if ($legacyName !== '' || $legacyDescription !== '') {
                    $list = [[
                        'id' => 'legacy-default',
                        'name' => mb_substr($legacyName, 0, PersonaService::NAME_MAX),
                        'description' => mb_substr($legacyDescription, 0, PersonaService::DESCRIPTION_MAX),
                    ]];
                    $activeId = 'legacy-default';
                }
            }
        }

        $merged = array_merge($before, $data);
        unset($merged['personas'], $merged['active_persona_id'], $merged['persona_name'], $merged['persona_description']);
        if ($list === []) {
            $merged['personas'] = [];
            $merged['active_persona_id'] = null;
            $merged['persona_name'] = '';
            $merged['persona_description'] = '';
        } else {
            if ($activeId === null || ! in_array($activeId, array_column($list, 'id'), true)) {
                $activeId = $list[0]['id'];
            }
            $active = $personas->find($list, $activeId) ?? $list[0];
            $merged['personas'] = array_values($list);
            $merged['active_persona_id'] = $active['id'];
            $merged['persona_name'] = $active['name'];
            $merged['persona_description'] = $active['description'];
        }

        $user = $this->user();
        $user->forceFill(['preferences' => $merged])->save();
        if (array_key_exists('push_notifications', $data) && $data['push_notifications'] && empty($before['push_notifications'])) {
            $tasks->bump($user, 'telegram', 1);
        }

        return $this->success($merged, '偏好已保存');
    }

    /** @return array<string, mixed> */
    protected function merged(PersonaService $personas): array
    {
        $saved = $this->savedPreferences();
        $merged = array_merge(self::DEFAULTS, $saved);
        $state = $personas->state($saved);
        $merged['personas'] = $state['personas'];
        $merged['active_persona_id'] = $state['active_persona_id'];
        if ($state['active'] !== null) {
            $merged['persona_name'] = $state['active']['name'];
            $merged['persona_description'] = $state['active']['description'];
        } else {
            $merged['persona_name'] = '';
            $merged['persona_description'] = '';
        }

        return $merged;
    }

    /** @return array<string, mixed> */
    protected function savedPreferences(): array
    {
        $saved = $this->user()->preferences;
        if (is_string($saved)) {
            $decoded = json_decode($saved, true);
            $saved = is_array($decoded) ? $decoded : [];
        }

        return is_array($saved) ? $saved : [];
    }
}
