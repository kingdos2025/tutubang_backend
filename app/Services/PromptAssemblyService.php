<?php

namespace App\Services;

use App\Models\ChatSession;
use App\Models\ModelPreset;
use App\Models\WorldBookEntry;
use App\Services\MvuService;

/**
 * 按 SillyTavern 的 prompt_order 模型组装 Chat Completion messages。
 *
 * ST 默认全局顺序（Default.json，character_id = 100001）：
 *   main → worldInfoBefore → charDescription → charPersonality → scenario
 *   → enhanceDefinitions(默认关) → nsfw → worldInfoAfter
 *   → dialogueExamples → chatHistory → jailbreak
 *
 * 角色卡字段不参与「覆盖预设」，而是填充预设里的 marker 槽位：
 *   characters.system_prompt              → main（ST 的 systemPromptOverride）
 *   characters.post_history_instructions  → jailbreak（ST 的 jailbreakPromptOverride）
 */
class PromptAssemblyService
{
    /** ST Default.json 的全局 prompt_order（enhanceDefinitions 默认关闭） */
    private const ST_ORDER = [
        ['identifier' => 'main', 'enabled' => true],
        ['identifier' => 'worldInfoBefore', 'enabled' => true],
        ['identifier' => 'charDescription', 'enabled' => true],
        ['identifier' => 'charPersonality', 'enabled' => true],
        ['identifier' => 'scenario', 'enabled' => true],
        ['identifier' => 'enhanceDefinitions', 'enabled' => false],
        ['identifier' => 'nsfw', 'enabled' => true],
        ['identifier' => 'worldInfoAfter', 'enabled' => true],
        ['identifier' => 'dialogueExamples', 'enabled' => true],
        ['identifier' => 'chatHistory', 'enabled' => true],
        ['identifier' => 'jailbreak', 'enabled' => true],
    ];

    /** 各槽位的默认定义；marker 槽位内容在生成时从角色卡/世界书注入 */
    private const ST_PROMPTS = [
        'main' => ['role' => 'system', 'content' => "Write {{char}}'s next reply in a fictional chat between {{char}} and {{user}}."],
        'nsfw' => ['role' => 'system', 'content' => ''],
        'enhanceDefinitions' => ['role' => 'system', 'content' => ''],
        'jailbreak' => ['role' => 'system', 'content' => ''],
        'worldInfoBefore' => ['role' => 'system', 'content' => ''],
        'worldInfoAfter' => ['role' => 'system', 'content' => ''],
        'charDescription' => ['role' => 'system', 'content' => ''],
        'charPersonality' => ['role' => 'system', 'content' => ''],
        'scenario' => ['role' => 'system', 'content' => ''],
        'personaDescription' => ['role' => 'system', 'content' => ''],
        'dialogueExamples' => ['role' => 'system', 'content' => ''],
        'chatHistory' => ['role' => 'system', 'content' => ''],
        'impersonate' => ['role' => 'system', 'content' => ''],
    ];

    public function build(ChatSession $session): array
    {
        $character = $session->character;
        $user = $session->user;
        $preset = $this->resolvePreset($session, $character);
        $prompts = $this->resolvePrompts($preset);
        $order = $this->resolveOrder($preset, $character);
        $history = $this->history($session);
        $persona = app(PersonaService::class)->forContext(
            is_array($user?->preferences) ? $user->preferences : [],
            is_array($session->context) ? $session->context : [],
        );
        $variables = $this->variables($character, $user, $persona);
        $mvu = app(MvuService::class);
        $mvuSnapshot = $mvu->stateAndDisplayForSession($session);
        $variables['__mvu_state'] = $mvuSnapshot['state'];
        $variables['__mvu_display'] = $mvuSnapshot['display'];
        $world = $this->worldInfo($session, $character, $this->scanText($history), $variables);

        $messages = [];
        foreach ($order as $item) {
            if (! is_array($item) || (array_key_exists('enabled', $item) && ! $item['enabled'])) {
                continue;
            }
            $identifier = (string) ($item['identifier'] ?? '');
            if ($identifier === '') {
                continue;
            }
            foreach ($this->slot($identifier, $prompts[$identifier] ?? [], $character, $preset, $user, $history, $world, $variables, $persona) as $message) {
                $messages[] = $message;
            }
        }

        return $this->injectMvuState($messages, $variables['__mvu_state']);
    }

    /** 会话指定 > 角色卡默认预设 > 全局默认预设 > 内置 ST 默认顺序 */
    private function resolvePreset(ChatSession $session, $character): ?ModelPreset
    {
        if ($session->preset) {
            return $session->preset;
        }
        if ($character && $character->default_preset_id) {
            $preset = ModelPreset::query()->find($character->default_preset_id);
            if ($preset) {
                return $preset;
            }
        }

        return ModelPreset::query()
            ->where(function ($q) use ($session): void {
                $q->whereNull('tenant_id');
                if ($session->tenant_id) {
                    $q->orWhere('tenant_id', $session->tenant_id);
                }
            })
            ->where('is_default', true)
            ->orderBy('id')
            ->first();
    }

    /** 预设 prompts 可以是 ST 原生的对象数组，也可以是 key => 文本的简写 */
    private function resolvePrompts(?ModelPreset $preset): array
    {
        $prompts = self::ST_PROMPTS;
        if (! $preset || ! is_array($preset->prompts)) {
            return $prompts;
        }

        foreach ($preset->prompts as $key => $value) {
            if (is_array($value)) {
                $identifier = (string) ($value['identifier'] ?? (is_int($key) ? '' : $key));
                if ($identifier === '') {
                    continue;
                }
                $prompts[$identifier] = array_merge($prompts[$identifier] ?? [], $value);
            } elseif (is_string($value) && ! is_int($key)) {
                $prompts[(string) $key] = array_merge($prompts[(string) $key] ?? [], ['content' => $value]);
            }
        }

        return $prompts;
    }

    /**
     * 支持 ST 的 [{character_id, order}, ...] 结构。
     * 匹配顺序：角色专属组 → ST 全局组 100001 → 旧版兼容组 100000 → 第一组。
     */
    private function resolveOrder(?ModelPreset $preset, $character): array
    {
        if (! $preset || ! is_array($preset->prompt_order) || $preset->prompt_order === []) {
            return self::ST_ORDER;
        }
        $orderData = $preset->prompt_order;

        if (array_is_list($orderData) && isset($orderData[0]['order'])) {
            $selected = null;
            if ($character) {
                foreach ($orderData as $list) {
                    if ((string) ($list['character_id'] ?? '') === (string) $character->id) {
                        $selected = $list;
                        break;
                    }
                }
            }
            if (! $selected) {
                foreach ($orderData as $list) {
                    if ((string) ($list['character_id'] ?? '') === '100001') {
                        $selected = $list;
                        break;
                    }
                }
            }
            if (! $selected) {
                foreach ($orderData as $list) {
                    if ((string) ($list['character_id'] ?? '') === '100000') {
                        $selected = $list;
                        break;
                    }
                }
            }
            $selected ??= $orderData[0];
            $order = $selected['order'] ?? null;

            return is_array($order) && $order !== [] ? $order : self::ST_ORDER;
        }

        if (isset($orderData['order']) && is_array($orderData['order'])) {
            return $orderData['order'];
        }

        return array_map(
            fn ($item) => is_array($item) ? $item : ['identifier' => (string) $item, 'enabled' => true],
            $orderData
        );
    }

    /** 当前用户消息已在 send() 里落库，这里直接取历史，避免再把同一条消息拼一遍 */
    private function history(ChatSession $session): array
    {
        $messages = $session->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->where('status', 'completed')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->reverse();

        $mvu = app(MvuService::class);

        return $messages->map(fn ($message) => [
            'role' => $message->role,
            // 旧消息可能仍把 <UpdateVariable> 存在 content 中；回放给模型前必须清理。
            'content' => $message->role === 'assistant' ? $mvu->messageBody($message) : (string) $message->content,
        ])->all();
    }

    /** 世界书关键词扫描范围：默认只看最近 2 条，与 ST 的 scan_depth 默认值一致 */
    private function scanText(array $history): string
    {
        return implode("\n", array_column(array_slice($history, -2), 'content'));
    }

    private function variables($character, $user, ?array $persona = null): array
    {
        $now = now();
        $personaName = trim((string) ($persona['name'] ?? ''));
        $userName = $personaName !== ''
            ? $personaName
            : (string) ($user?->profile?->display_name ?: $user?->name ?: '用户');

        return [
            'char' => (string) ($character->name ?? '助手'),
            'charIfNotGroup' => (string) ($character->name ?? '助手'),
            'user' => $userName,
            'date' => $now->toDateString(),
            'time' => $now->format('H:i'),
            'datetime' => $now->toDateTimeString(),
            'personaName' => $userName,
        ];
    }

    private function substitute(string $text, array $variables): string
    {
        if ($text === '') {
            return '';
        }

        $result = strtr($text, [
            '{{char}}' => $variables['char'],
            '{{charIfNotGroup}}' => $variables['charIfNotGroup'],
            '{{user}}' => $variables['user'],
            '{{charName}}' => $variables['char'],
            '{{userName}}' => $variables['user'],
            '{{personaName}}' => $variables['personaName'],
            '{{date}}' => $variables['date'],
            '{{time}}' => $variables['time'],
            '{{datetime}}' => $variables['datetime'],
        ]);

        return app(MvuService::class)->renderPromptMacros(
            $result,
            is_array($variables['__mvu_state'] ?? null) ? $variables['__mvu_state'] : [],
            is_array($variables['__mvu_display'] ?? null) ? $variables['__mvu_display'] : [],
        );
    }

    /**
     * 把当前 MVU 状态作为独立 system 区块注入到最近一条用户消息之前。
     * 卡片世界书若已经通过变量宏渲染了状态，则不重复注入。
     */
    private function injectMvuState(array $messages, array $state): array
    {
        $mvu = app(MvuService::class);
        $state = $mvu->promptState($state);
        $stateJson = $mvu->formatPromptState($state);
        $hasStateBlock = false;
        $hasMvuProtocol = false;
        $hasReminder = false;
        foreach ($messages as $message) {
            $content = (string) ($message['content'] ?? '');
            if (str_contains($content, '<status_current_variable>')
                || ($state !== [] && str_contains($content, $stateJson))) {
                $hasStateBlock = true;
            }
            if (preg_match('/<UpdateVariable\b/i', $content)) {
                $hasMvuProtocol = true;
            }
            if (str_contains($content, '<mvu_update_reminder>')) {
                $hasMvuProtocol = true;
                $hasReminder = true;
            }
        }
        // 协议可能来自角色卡/世界书（提示词里已有 UpdateVariable），但此时状态还没初始化。
        // 只要存在 MVU 协议，即使状态为空也要补一轮提醒，否则模型在首轮之后不会继续输出变量块。
        $hasMvuPrompt = $state !== [] || $hasMvuProtocol;
        if (! $hasMvuPrompt || ($hasStateBlock && $hasReminder)) {
            return $messages;
        }

        $position = count($messages);
        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if (($messages[$index]['role'] ?? '') === 'user') {
                $position = $index;
                break;
            }
        }
        $reminder = '<mvu_update_reminder>本轮正文结束后，仍须按角色卡的变量规则输出 '
            .'<UpdateVariable><Analysis>…</Analysis><JSONPatch>…</JSONPatch></UpdateVariable>；'
            .'没有字段变化时 JSONPatch 输出空数组。变量块不要混入故事正文。</mvu_update_reminder>';
        $content = '';
        if (! $hasStateBlock && $state !== []) {
            $content .= $mvu->promptStateBlock($state)."\n";
        }
        if (! $hasReminder) {
            $content .= $reminder;
        }
        array_splice($messages, $position, 0, [[
            'role' => 'system',
            'content' => trim($content),
        ]]);

        return $messages;
    }

    /** 常量条目常驻；selective 条目按 keys/keysecondary 命中最近对话；position 0 → 角色卡前，其它 → 角色卡后 */
    private function worldInfo(ChatSession $session, $character, string $scanText, array $variables): array
    {
        $result = ['before' => [], 'after' => []];
        $bookIds = [];
        if (is_array($session->world_book_ids)) {
            $bookIds = array_merge($bookIds, $session->world_book_ids);
        }
        if ($character) {
            if ($character->default_world_book_id) {
                $bookIds[] = $character->default_world_book_id;
            }
            $bookIds = array_merge($bookIds, $character->worldBooks()->pluck('world_books.id')->all());
        }
        $bookIds = array_values(array_unique(array_filter($bookIds, 'is_numeric')));
        if ($bookIds === []) {
            return $result;
        }

        $entries = WorldBookEntry::query()
            ->whereIn('world_book_id', $bookIds)
            ->where('disable', false)
            ->orderBy('sort_order')
            ->orderBy('uid')
            ->get();

        foreach ($entries as $entry) {
            if (! $this->entryActive($entry, $scanText)) {
                continue;
            }
            $content = $this->substitute((string) $entry->content, $variables);
            if (trim($content) === '') {
                continue;
            }
            $role = in_array($entry->role, ['system', 'user', 'assistant'], true) ? $entry->role : 'system';
            $result[(int) $entry->position === 0 ? 'before' : 'after'][] = ['role' => $role, 'content' => $content];
        }

        return $result;
    }

    private function entryActive(WorldBookEntry $entry, string $scanText): bool
    {
        if ($entry->constant) {
            return true;
        }
        // 主关键词：普通条目（keys 命中即触发）与角色卡内嵌 character_book 条目都走这里。
        // 之前错误地要求 selective=true 才触发，导致默认 selective=false 的条目永远不生效。
        $primaryKeys = $this->flattenKeys([$entry->keys]);
        if ($primaryKeys === []) {
            return false;
        }

        $caseSensitive = (bool) $entry->case_sensitive;
        $wholeWords = (bool) $entry->match_whole_words;
        $text = $caseSensitive ? $scanText : mb_strtolower($scanText);

        $matchesAny = function (array $keys) use ($text, $caseSensitive, $wholeWords): bool {
            foreach ($keys as $key) {
                $needle = $caseSensitive ? $key : mb_strtolower($key);
                if ($wholeWords) {
                    if (preg_match('/(?<![\p{L}\p{N}_])'.preg_quote($needle, '/').'(?![\p{L}\p{N}_])/u', $text)) {
                        return true;
                    }
                } elseif ($needle !== '' && str_contains($text, $needle)) {
                    return true;
                }
            }

            return false;
        };

        if (! $matchesAny($primaryKeys)) {
            return false;
        }

        // selective：在命中主关键词的同时还要命中至少一个 keysecondary（SillyTavern 0 = AND ANY）。
        if ($entry->selective) {
            $secondaryKeys = $this->flattenKeys([$entry->keysecondary]);
            if ($secondaryKeys !== [] && ! $matchesAny($secondaryKeys)) {
                return false;
            }
        }

        return true;
    }

    private function flattenKeys($keys): array
    {
        $flattened = [];
        array_walk_recursive($keys, function ($value) use (&$flattened): void {
            if (is_string($value) || is_numeric($value)) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $flattened[] = $value;
                }
            }
        });

        return $flattened;
    }

    private function slot(
        string $identifier,
        array $definition,
        $character,
        ?ModelPreset $preset,
        $user,
        array $history,
        array $world,
        array $variables,
        ?array $persona = null
    ): array {
        if ($identifier === 'chatHistory') {
            return $history;
        }
        if ($identifier === 'worldInfoBefore') {
            return $world['before'];
        }
        if ($identifier === 'worldInfoAfter') {
            return $world['after'];
        }

        $role = strtolower((string) ($definition['role'] ?? 'system'));
        if (! in_array($role, ['system', 'user', 'assistant'], true)) {
            $role = 'system';
        }
        $content = (string) ($definition['content'] ?? '');

        switch ($identifier) {
            case 'main':
                // ST: 角色卡 system_prompt 覆盖 main；旧数据只有 preset.system_prompt 时仍作兜底
                if ($character && filled($character->system_prompt)) {
                    $content = (string) $character->system_prompt;
                } elseif ($preset && filled($preset->system_prompt)) {
                    $content = (string) $preset->system_prompt;
                }
                break;
            case 'jailbreak':
                if ($character && filled($character->post_history_instructions)) {
                    $content = (string) $character->post_history_instructions;
                } elseif ($preset && filled($preset->post_history_instructions)) {
                    $content = (string) $preset->post_history_instructions;
                }
                break;
            case 'charDescription':
                $content = (string) ($character->description ?? '');
                break;
            case 'charPersonality':
                $content = (string) ($character->personality ?? '');
                break;
            case 'scenario':
                $content = (string) ($character->scenario ?? '');
                break;
            case 'dialogueExamples':
                $content = (string) ($character->mes_example ?? '');
                break;
            case 'personaDescription':
                if ($persona !== null) {
                    // 会话选中的人设优先（空描述不回落账号 bio，避免串用其他人设）
                    $content = trim((string) ($persona['description'] ?? ''));
                } else {
                    // 尚未配置任何人设时保留旧行为：使用账号简介
                    $content = (string) ($user?->profile?->bio ?? '');
                }
                break;
            case 'impersonate':
                $content = (string) ($preset->impersonation_prompt ?? '');
                break;
        }

        $content = $this->substitute($content, $variables);
        if (trim($content) === '') {
            return [];
        }

        return [['role' => $role, 'content' => $content]];
    }
}
