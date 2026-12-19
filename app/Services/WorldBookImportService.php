<?php

namespace App\Services;

use App\Models\WorldBook;
use App\Models\WorldBookEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 世界书文件导入服务（对齐 SillyTavern 文件格式）。
 *
 * 支持：
 * - SillyTavern World Info 导出格式（entries 为 uid 映射或数组，字段 key / keysecondary / order / position ...）
 * - Chara Card V2 / V3 内嵌 character_book（keys / secondary_keys / enabled / insertion_order / extensions ...）
 * - 兼容旧版常见格式：Risu Lorebook、NovelAI Lorebook、Agnai Memory Book
 *
 * 解析结果统一映射到 world_books / world_book_entries 现有字段，
 * 书籍与条目在同一个数据库事务内写入，避免导入一半的脏数据。
 */
class WorldBookImportService
{
    /** 单次导入的条目上限，避免超大文件拖垮请求 */
    public const MAX_ENTRIES = 2000;

    /**
     * 解析并落库。
     *
     * @param  array<string, mixed>  $decoded  已 json_decode 的原始内容
     * @param  string  $fallbackName  文件里没有名称时使用的默认世界书名（通常是文件名）
     * @param  array<string, mixed>  $overrides  覆盖字段（如内嵌世界书由角色卡指定的名称）
     * @return array{book: WorldBook, entries_count: int}
     */
    public function importDecoded(array $decoded, string $fallbackName, ?int $creatorId, ?int $tenantId, array $overrides = []): array
    {
        $parsed = $this->parse($decoded, $fallbackName);

        return DB::transaction(function () use ($parsed, $creatorId, $tenantId, $overrides): array {
            $book = WorldBook::create([
                'tenant_id' => $tenantId,
                'creator_id' => $creatorId,
                'name' => $overrides['name'] ?? $parsed['name'],
                'description' => $overrides['description'] ?? $parsed['description'],
                'spec' => $parsed['spec'],
                'spec_version' => $parsed['spec_version'],
                'settings' => $parsed['settings'] ?: null,
                'is_public' => false,
                'status' => 'draft',
            ]);

            $now = now();
            $rows = [];
            foreach ($parsed['entries'] as $entry) {
                $rows[] = $this->toRow($entry, (int) $book->id, $now);
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                WorldBookEntry::insert($chunk);
            }

            return ['book' => $book, 'entries_count' => count($rows)];
        });
    }

    /**
     * 解析为规范化的世界书结构（不落库，便于复用 / 测试）。
     *
     * @return array{name: string, description: ?string, spec: string, spec_version: string, settings: array<string, mixed>, entries: array<int, array<string, mixed>>, format: string}
     */
    public function parse(array $decoded, string $fallbackName = ''): array
    {
        // 直接拖入角色卡 JSON 时，如果卡内嵌了 character_book，也允许取出世界书。
        if (isset($decoded['character_book']) && is_array($decoded['character_book'])) {
            $decoded = $decoded['character_book'];
        } elseif (isset($decoded['data']['character_book']) && is_array($decoded['data']['character_book'])) {
            $decoded = $decoded['data']['character_book'];
        }

        $format = $this->detectFormat($decoded);

        if ($format !== 'risu' && (! isset($decoded['entries']) || ! is_array($decoded['entries']))) {
            throw new InvalidArgumentException('未找到世界书条目（entries），请确认是 SillyTavern 导出的世界书 JSON');
        }

        $rawEntries = $format === 'risu' ? [] : $decoded['entries'];
        $entries = [];

        if ($format === 'world_info') {
            foreach ($rawEntries as $key => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entries[] = $this->normalizeEntry($entry, $format, count($entries), $this->intUid($key, null));
            }
        } elseif ($format === 'character_book') {
            foreach (array_values($rawEntries) as $index => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entries[] = $this->normalizeEntry($entry, $format, count($entries), null);
            }
        } elseif ($format === 'risu') {
            $rawEntries = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
            foreach (array_values($rawEntries) as $index => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entries[] = $this->fromRisuEntry($entry, count($entries), $index);
            }
        } elseif ($format === 'novel') {
            foreach (array_values($rawEntries) as $index => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entries[] = $this->fromNovelEntry($entry, count($entries), $index);
            }
        } elseif ($format === 'agnai') {
            foreach (array_values($rawEntries) as $index => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $entries[] = $this->fromAgnaiEntry($entry, count($entries), $index);
            }
        }

        if (count($entries) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('世界书条目过多（最多 '.self::MAX_ENTRIES.' 条），请拆分后分批导入');
        }

        $entries = $this->ensureUniqueUids($entries);

        // 顶层 name / description 可选；ST 导出文件通常没有 name，此时使用文件名。
        $rawName = $decoded['name'] ?? '';
        $name = is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : trim($fallbackName);
        if ($name === '') {
            $name = '导入的世界书';
        }
        $name = $this->limit($name, 191);

        $rawDescription = $decoded['description'] ?? null;
        $description = is_string($rawDescription) && trim($rawDescription) !== '' ? trim($rawDescription) : null;

        // 其余顶层字段（scan_depth / token_budget / recursive_scanning / extensions ...）保存在 settings 中，
        // 导出时原样还原，避免导入导出丢字段。
        $settings = $decoded;
        unset($settings['entries'], $settings['name'], $settings['description'], $settings['originalData']);

        return [
            'name' => $name,
            'description' => $description,
            'spec' => 'world_info',
            'spec_version' => '2.0',
            'settings' => is_array($settings) ? $settings : [],
            'entries' => $entries,
            'format' => $format,
        ];
    }

    private function detectFormat(array $decoded): string
    {
        if (($decoded['kind'] ?? null) === 'memory' && isset($decoded['entries'])) {
            return 'agnai';
        }
        if (($decoded['type'] ?? null) === 'risu' && isset($decoded['data']) && is_array($decoded['data'])) {
            return 'risu';
        }

        $entries = $decoded['entries'] ?? null;
        if (! is_array($entries)) {
            return 'world_info';
        }

        if (array_key_exists('lorebookVersion', $decoded)) {
            return 'novel';
        }

        $sample = null;
        foreach ($entries as $entry) {
            if (is_array($entry)) {
                $sample = $entry;
                break;
            }
        }
        if ($sample === null) {
            return 'world_info';
        }

        // character_book 使用 keys / secondary_keys / insertion_order / enabled / position:"before_char"；
        // SillyTavern 世界书导出使用 key / keysecondary / order / disable / position:0。
        if (array_key_exists('key', $sample) || array_key_exists('keysecondary', $sample)) {
            return 'world_info';
        }
        if (array_key_exists('keys', $sample) || array_key_exists('secondary_keys', $sample)) {
            return 'character_book';
        }
        if (($sample['position'] ?? null) === 'before_char' || ($sample['position'] ?? null) === 'after_char') {
            return 'character_book';
        }

        return 'world_info';
    }

    /**
     * 统一映射单个条目（世界书导出 / character_book 两套字段名都兼容）。
     *
     * @return array<string, mixed>
     */
    private function normalizeEntry(array $entry, string $format, int $fallbackUid, ?int $keyUid = null): array
    {
        $ext = is_array($entry['extensions'] ?? null) ? $entry['extensions'] : [];
        $pick = static function (array $names, mixed $default = null) use ($entry, $ext): mixed {
            foreach ($names as $name) {
                if (array_key_exists($name, $entry) && $entry[$name] !== null) {
                    return $entry[$name];
                }
            }
            foreach ($names as $name) {
                if (array_key_exists($name, $ext) && $ext[$name] !== null) {
                    return $ext[$name];
                }
            }

            return $default;
        };

        $uidRaw = $pick(['uid'], $keyUid ?? $fallbackUid);
        $uid = is_numeric($uidRaw) ? max(0, (int) $uidRaw) : $fallbackUid;

        $keys = $this->stringList($pick(['key', 'keys'], []));
        $keysecondary = $this->stringList($pick(['keysecondary', 'secondary_keys', 'secondaryKeys'], []));

        $comment = $this->scalarString($pick(['comment', 'name', 'memo'], ''));
        $content = $this->scalarString($entry['content'] ?? '');

        $constant = $this->bool($pick(['constant'], false));
        $selective = $this->bool($pick(['selective'], $format === 'character_book' ? false : true));

        $enabled = $pick(['enabled'], null);
        $disable = $pick(['disable'], null);
        $disable = $disable !== null ? $this->bool($disable) : ($enabled !== null ? ! $this->bool($enabled) : false);

        $order = $pick(['order', 'insertion_order', 'sort_order'], 100);
        $position = $pick(['position'], 0);
        if (is_string($position)) {
            $position = match (strtolower($position)) {
                'before_char', 'before' => 0,
                'after_char', 'after' => 1,
                default => is_numeric($position) ? (int) $position : 0,
            };
        }
        // character_book 的扩展字段位置（数字）优先于 spec 的 before/after 字符串。
        if ($format === 'character_book' && isset($ext['position']) && is_numeric($ext['position'])) {
            $position = (int) $ext['position'];
        }

        $probability = $this->int($pick(['probability'], 100), 100, 0, 10000);
        $depth = $this->int($pick(['depth'], 4), 4, 0, 10000);

        $role = $pick(['role'], null);
        $role = $this->roleString($role);

        $nullableInt = static function (mixed $value): ?int {
            if ($value === null || $value === '') {
                return null;
            }

            return is_numeric($value) ? max(0, (int) $value) : null;
        };
        $nullableBool = static function (mixed $value): ?bool {
            if ($value === null || $value === '') {
                return null;
            }
            if (is_bool($value)) {
                return $value;
            }

            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        };

        $delayUntil = $pick(['delayUntilRecursion', 'delay_until_recursion'], false);
        $delayUntil = is_numeric($delayUntil) ? ((int) $delayUntil > 0) : $this->bool($delayUntil);

        $displayIndex = $pick(['displayIndex', 'display_index'], $fallbackUid);

        return [
            'uid' => $uid,
            'content' => $content,
            'comment' => $this->limit($comment, 191),
            'keys' => $keys,
            'keysecondary' => $keysecondary,
            'constant' => $constant,
            'selective' => $selective,
            'sort_order' => $this->int($order, 100, 0, 4294967295),
            'position' => $this->int($position, 0, 0, 7),
            'disable' => $disable,
            'display_index' => $this->int($displayIndex, $fallbackUid, 0, 4294967295),
            'add_memo' => $this->bool($pick(['addMemo', 'add_memo'], $comment !== '')),
            'group_name' => ($group = $this->scalarString($pick(['group', 'group_name'], ''))) === '' ? null : $this->limit($group, 191),
            'group_override' => $this->bool($pick(['groupOverride', 'group_override'], false)),
            'group_weight' => $this->int($pick(['groupWeight', 'group_weight'], 100), 100, 0, 4294967295),
            // sticky / cooldown / delay 在表中为非空无符号整数，null 等价于 0（不启用定时效果）
            'sticky' => $this->int($pick(['sticky'], 0), 0, 0, 4294967295),
            'cooldown' => $this->int($pick(['cooldown'], 0), 0, 0, 4294967295),
            'delay' => $this->int($pick(['delay'], 0), 0, 0, 4294967295),
            'probability' => $probability,
            'use_probability' => $this->bool($pick(['useProbability', 'use_probability'], true)),
            'depth' => $depth,
            'role' => $role,
            'vectorized' => $this->bool($pick(['vectorized'], false)),
            'exclude_recursion' => $this->bool($pick(['excludeRecursion', 'exclude_recursion'], false)),
            'prevent_recursion' => $this->bool($pick(['preventRecursion', 'prevent_recursion'], false)),
            'delay_until_recursion' => (bool) $delayUntil,
            'scan_depth' => $nullableInt($pick(['scanDepth', 'scan_depth'], null)),
            'case_sensitive' => $nullableBool($pick(['caseSensitive', 'case_sensitive'], null)),
            'match_whole_words' => $nullableBool($pick(['matchWholeWords', 'match_whole_words'], null)),
            'use_group_scoring' => $nullableBool($pick(['useGroupScoring', 'use_group_scoring'], null)),
            'automation_id' => ($automation = $this->scalarString($pick(['automationId', 'automation_id'], ''))) === '' ? null : $this->limit($automation, 191),
        ];
    }

    /** @return array<string, mixed> */
    private function fromRisuEntry(array $entry, int $fallbackUid, int $index): array
    {
        $probability = $entry['activationPercent'] ?? 100;

        return $this->normalizeEntry([
            'uid' => $fallbackUid,
            'key' => $this->splitLegacyKeys($entry['key'] ?? ''),
            'keysecondary' => $this->splitLegacyKeys($entry['secondkey'] ?? ''),
            'comment' => $entry['comment'] ?? '',
            'content' => $entry['content'] ?? '',
            'constant' => (bool) ($entry['alwaysActive'] ?? false),
            'selective' => (bool) ($entry['selective'] ?? false),
            'order' => $entry['insertorder'] ?? 100,
            'position' => 0,
            'disable' => false,
            'addMemo' => true,
            'displayIndex' => $index,
            'probability' => is_numeric($probability) ? $probability : 100,
            'useProbability' => true,
        ], 'risu', $fallbackUid);
    }

    /** @return array<string, mixed> */
    private function fromNovelEntry(array $entry, int $fallbackUid, int $index): array
    {
        $displayName = $this->scalarString($entry['displayName'] ?? '');
        $enabled = $entry['enabled'] ?? true;
        $context = is_array($entry['contextConfig'] ?? null) ? $entry['contextConfig'] : [];

        return $this->normalizeEntry([
            'uid' => $fallbackUid,
            'keys' => $this->stringList($entry['keys'] ?? []),
            'keysecondary' => [],
            'comment' => $displayName,
            'content' => $entry['text'] ?? '',
            'constant' => false,
            'selective' => false,
            'order' => $context['budgetPriority'] ?? 0,
            'position' => 0,
            'disable' => ! $this->bool($enabled),
            'addMemo' => trim($displayName) !== '',
            'displayIndex' => $index,
            'probability' => 100,
            'useProbability' => true,
        ], 'novel', $fallbackUid);
    }

    /** @return array<string, mixed> */
    private function fromAgnaiEntry(array $entry, int $fallbackUid, int $index): array
    {
        $name = $this->scalarString($entry['name'] ?? '');

        return $this->normalizeEntry([
            'uid' => $fallbackUid,
            'keys' => $this->stringList($entry['keywords'] ?? []),
            'keysecondary' => [],
            'comment' => $name,
            'content' => $entry['entry'] ?? '',
            'constant' => false,
            'selective' => false,
            'order' => $entry['weight'] ?? 100,
            'position' => 0,
            'disable' => ! $this->bool($entry['enabled'] ?? true),
            'addMemo' => trim($name) !== '',
            'displayIndex' => $index,
            'probability' => 100,
            'useProbability' => true,
        ], 'agnai', $fallbackUid);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array<string, mixed>>
     */
    private function ensureUniqueUids(array $entries): array
    {
        $used = [];
        $next = 0;
        foreach ($entries as &$entry) {
            $uid = (int) $entry['uid'];
            if ($uid < 0 || isset($used[$uid])) {
                while (isset($used[$next])) {
                    $next++;
                }
                $uid = $next;
            }
            $used[$uid] = true;
            $entry['uid'] = $uid;
        }
        unset($entry);

        return $entries;
    }

    /**
     * 转成 world_book_entries 表的批量插入行。
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function toRow(array $entry, int $bookId, $now): array
    {
        $bool = static fn (mixed $value): int => $value ? 1 : 0;
        $nullableBool = static fn (mixed $value): ?int => $value === null ? null : ($value ? 1 : 0);

        return [
            'world_book_id' => $bookId,
            'uid' => $entry['uid'],
            'content' => $entry['content'],
            'comment' => $entry['comment'],
            'keys' => json_encode($entry['keys'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'keysecondary' => json_encode($entry['keysecondary'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'constant' => $bool($entry['constant']),
            'selective' => $bool($entry['selective']),
            'sort_order' => $entry['sort_order'],
            'position' => $entry['position'],
            'disable' => $bool($entry['disable']),
            'display_index' => $entry['display_index'],
            'add_memo' => $bool($entry['add_memo']),
            'group_name' => $entry['group_name'],
            'group_override' => $bool($entry['group_override']),
            'group_weight' => $entry['group_weight'],
            'sticky' => $entry['sticky'],
            'cooldown' => $entry['cooldown'],
            'delay' => $entry['delay'],
            'probability' => $entry['probability'],
            'use_probability' => $bool($entry['use_probability']),
            'depth' => $entry['depth'],
            'role' => $entry['role'],
            'vectorized' => $bool($entry['vectorized']),
            'exclude_recursion' => $bool($entry['exclude_recursion']),
            'prevent_recursion' => $bool($entry['prevent_recursion']),
            'delay_until_recursion' => $bool($entry['delay_until_recursion']),
            'scan_depth' => $entry['scan_depth'],
            'case_sensitive' => $nullableBool($entry['case_sensitive']),
            'match_whole_words' => $nullableBool($entry['match_whole_words']),
            'use_group_scoring' => $nullableBool($entry['use_group_scoring']),
            'automation_id' => $entry['automation_id'],
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** @return array<int, string> */
    private function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return $this->splitLegacyKeys($value);
        }
        if (! is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $item) {
            if (is_string($item) || is_numeric($item)) {
                $text = trim((string) $item);
                if ($text !== '') {
                    $result[] = $text;
                }
            }
        }

        return array_values(array_unique($result));
    }

    /** @return array<int, string> */
    private function splitLegacyKeys(mixed $value): array
    {
        if (is_array($value)) {
            return $this->stringList($value);
        }
        if (! is_string($value)) {
            return [];
        }
        $parts = preg_split('/\s*,\s*/u', trim($value)) ?: [];
        $result = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $result[] = $part;
            }
        }

        return array_values(array_unique($result));
    }

    private function intUid(mixed $key, ?int $default): ?int
    {
        if (is_int($key)) {
            return $key;
        }
        if (is_string($key) && ctype_digit($key)) {
            return (int) $key;
        }

        return $default;
    }

    private function scalarString(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    private function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
        }

        return (bool) $value;
    }

    private function int(mixed $value, int $default, int $min = 0, int $max = PHP_INT_MAX): int
    {
        if (! is_numeric($value)) {
            return $default;
        }
        $number = (int) $value;

        return max($min, min($max, $number));
    }

    private function roleString(mixed $role): ?string
    {
        if ($role === null || $role === '') {
            return null;
        }
        if (is_numeric($role)) {
            return match ((int) $role) {
                0 => 'system',
                1 => 'user',
                2 => 'assistant',
                default => 'system',
            };
        }
        if (is_string($role)) {
            $normalized = strtolower(trim($role));

            return in_array($normalized, ['system', 'user', 'assistant'], true) ? $normalized : null;
        }

        return null;
    }

    private function limit(string $text, int $length): string
    {
        return mb_substr($text, 0, $length);
    }
}
