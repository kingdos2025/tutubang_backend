<?php

namespace App\Services;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 用户级多人设（personas）存取与解析。
 *
 * 存储于 users.preferences JSON，无需额外数据表 / 迁移：
 *   personas: [{ id, name, description }, ...]  最多 20 个
 *   active_persona_id: 新会话默认使用的人设 id
 *   persona_name / persona_description: 当前默认人设的兼容镜像（旧客户端 / 旧接口仍可读写）
 *
 * 单会话可在 chat_sessions.context.persona_id 指定自己使用的人设；
 * 会话切换人设不影响其他人的会话，也不强制覆盖账号默认人设。
 */
class PersonaService
{
    public const MAX_PERSONAS = 20;

    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    public const NAME_MAX = 64;

    public const DESCRIPTION_MAX = 4000;

    public function newId(): string
    {
        return 'p_'.Str::lower(Str::random(12));
    }

    /**
     * 把任意来源（JSON 字符串 / 数组）的偏好统一成状态。
     *
     * @return array{personas:array<int,array{id:string,name:string,description:string}>,active_persona_id:?string,active:?array}
     */
    public function state($prefs): array
    {
        $prefs = $this->asArray($prefs);
        $hasExplicitList = array_key_exists('personas', $prefs) && is_array($prefs['personas']);
        $list = $this->normalize($prefs['personas'] ?? []);

        if ($list === [] && ! $hasExplicitList) {
            // 兼容升级前的单人人设字段
            $legacyName = trim((string) ($prefs['persona_name'] ?? ''));
            $legacyDescription = trim((string) ($prefs['persona_description'] ?? ''));
            if ($legacyName !== '' || $legacyDescription !== '') {
                $list[] = [
                    'id' => 'legacy-default',
                    'name' => mb_substr($legacyName, 0, self::NAME_MAX),
                    'description' => mb_substr($legacyDescription, 0, self::DESCRIPTION_MAX),
                ];
            }
        }

        $activeId = isset($prefs['active_persona_id']) && is_string($prefs['active_persona_id'])
            ? trim($prefs['active_persona_id'])
            : null;
        $active = $activeId !== null && $activeId !== '' ? $this->find($list, $activeId) : null;
        if (! $active) {
            $active = $list[0] ?? null;
        }

        return [
            'personas' => $list,
            'active_persona_id' => $active['id'] ?? null,
            'active' => $active,
        ];
    }

    /**
     * 规范化已保存的数据（用于读取，宽容处理缺 ID / 重复 ID 的旧数据）。
     *
     * @return array<int,array{id:string,name:string,description:string}>
     */
    public function normalize($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        $ids = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '' || ! preg_match(self::ID_PATTERN, $id) || isset($ids[$id])) {
                continue;
            }
            $name = mb_substr(trim((string) ($item['name'] ?? '')), 0, self::NAME_MAX);
            $description = mb_substr(trim((string) ($item['description'] ?? '')), 0, self::DESCRIPTION_MAX);
            $ids[$id] = true;
            $out[] = ['id' => $id, 'name' => $name, 'description' => $description];
            if (count($out) >= self::MAX_PERSONAS) {
                break;
            }
        }

        return $out;
    }

    /**
     * 校验并清洗前端提交的完整人设列表（缺 ID 自动生成，空名称 / 重复 ID 报 422）。
     *
     * @return array<int,array{id:string,name:string,description:string}>
     *
     * @throws ValidationException
     */
    public function sanitize(array $raw): array
    {
        if (count($raw) > self::MAX_PERSONAS) {
            throw ValidationException::withMessages(['personas' => ['最多保存 '.self::MAX_PERSONAS.' 个人设，请先删除不用的']]);
        }
        $out = [];
        $ids = [];
        foreach (array_values($raw) as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(["personas.$index" => ['人设格式不正确']]);
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                $id = $this->newId();
            }
            if (! preg_match(self::ID_PATTERN, $id)) {
                throw ValidationException::withMessages(["personas.$index.id" => ['人设 ID 格式不正确']]);
            }
            if (isset($ids[$id])) {
                throw ValidationException::withMessages(["personas.$index.id" => ['人设 ID 不能重复']]);
            }
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                throw ValidationException::withMessages(["personas.$index.name" => ['请填写人设名称']]);
            }
            if (mb_strlen($name) > self::NAME_MAX) {
                throw ValidationException::withMessages(["personas.$index.name" => ['人设名称不能超过 '.self::NAME_MAX.' 个字']]);
            }
            $description = trim((string) ($item['description'] ?? ''));
            if (mb_strlen($description) > self::DESCRIPTION_MAX) {
                throw ValidationException::withMessages(["personas.$index.description" => ['人设描述不能超过 '.self::DESCRIPTION_MAX.' 个字']]);
            }
            $ids[$id] = true;
            $out[] = ['id' => $id, 'name' => $name, 'description' => $description];
        }

        return $out;
    }

    /** @return ?array{id:string,name:string,description:string} */
    public function find(array $personas, ?string $id): ?array
    {
        if ($id === null || $id === '') {
            return null;
        }
        foreach ($personas as $persona) {
            if (($persona['id'] ?? null) === $id) {
                return $persona;
            }
        }

        return null;
    }

    /**
     * 解析某段对话应使用的人设：
     *   会话 context.persona_id 有效 → 优先；
     *   否则账号默认 active_persona_id → 第一个有效人设；
     *   都没有则返回 null（不注入人设描述，用户名回退账号昵称）。
     *
     * @return ?array{id:string,name:string,description:string}
     */
    public function forContext($prefs, array $context = []): ?array
    {
        $state = $this->state($prefs);
        $sessionId = isset($context['persona_id']) && is_string($context['persona_id']) ? trim($context['persona_id']) : '';
        if ($sessionId !== '') {
            $selected = $this->find($state['personas'], $sessionId);
            if ($selected) {
                return $selected;
            }
        }

        return $state['active'];
    }

    /** @return array<string, mixed> */
    protected function asArray($prefs): array
    {
        if (is_array($prefs)) {
            return $prefs;
        }
        if (is_string($prefs) && $prefs !== '') {
            $decoded = json_decode($prefs, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
