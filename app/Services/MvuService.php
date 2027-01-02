<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\WorldBookEntry;
use App\Services\Mvu\YamlLiteParser;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * MVU（变量更新）对话格式服务。
 *
 * 负责三件事：
 * 1. 把 AI 回复里的 <UpdateVariable> 块从正文拆出，解析 <Analysis> / <JSONPatch>；
 * 2. 将 JSONPatch（replace / delta / insert / remove / move / copy / test）应用到会话变量；
 * 3. 为后续提示词提供当前状态，并把状态注入卡片里常见的 MVU 变量宏。
 *
 * 这里只处理 MVU ZOD 风格：路径相对于变量根，叶子是普通标量/对象/数组。
 * 旧版 MVU Beta 的 _.set('路径[0]', 旧, 新) 命令不在此解析范围内。
 */
class MvuService
{
    private const BLOCK_RE = '/<UpdateVariable\b[^>]*>([\s\S]*?)<\/UpdateVariable\s*>/i';

    private const ANALYSIS_RE = '/<Analysis\b[^>]*>([\s\S]*?)<\/Analysis\s*>/i';

    private const PATCH_RE = '/<(json_?patch)\b[^>]*>([\s\S]*?)<\/\1\s*>/i';

    /**
     * 离线/在线共用的纯解析入口，不访问数据库。
     *
     * @return array{
     *   body:string,
     *   blocks:array<int, array{analysis:string,patches:array<int, array>,error:?string}>,
     *   analysis:string,
     *   patches:array<int, array>,
     *   has_update:bool,
     *   unclosed:bool,
     *   errors:array<int, string>
     * }
     */
    public function parse(string $raw): array
    {
        $blocks = [];
        $errors = [];
        $unclosed = false;

        if (preg_match_all(self::BLOCK_RE, $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $index => $match) {
                $inner = $match[1];
                $analysis = '';
                $patches = [];
                $error = null;

                if (preg_match(self::ANALYSIS_RE, $inner, $analysisMatch)) {
                    $analysis = trim($analysisMatch[1]);
                }

                if (! preg_match(self::PATCH_RE, $inner, $patchMatch)) {
                    $error = '第 '.($index + 1).' 个变量块缺少 <JSONPatch>';
                } else {
                    [$patches, $error] = $this->decodePatchPayload($patchMatch[2], $index);
                }

                if ($error !== null) {
                    $errors[] = $error;
                }
                $blocks[] = ['analysis' => $analysis, 'patches' => $patches, 'error' => $error];
            }
        }

        $clean = preg_replace(self::BLOCK_RE, '', $raw) ?? $raw;
        if (preg_match('/<UpdateVariable\b/i', $clean, $unclosedMatch, PREG_OFFSET_CAPTURE)) {
            $unclosed = true;
            $errors[] = '存在未闭合的 <UpdateVariable> 块，尾段已从正文隐藏';
            $clean = substr($clean, 0, (int) $unclosedMatch[0][1]);
        }

        $clean = preg_replace("/[ \t]+$/m", '', $clean) ?? $clean;
        $clean = preg_replace("/\n{3,}/", "\n\n", $clean) ?? $clean;

        $patches = [];
        $analyses = [];
        foreach ($blocks as $block) {
            if ($block['analysis'] !== '') {
                $analyses[] = $block['analysis'];
            }
            foreach ($block['patches'] as $operation) {
                $patches[] = $operation;
            }
        }

        return [
            'body' => trim($clean),
            'blocks' => $blocks,
            'analysis' => implode("\n\n", $analyses),
            'patches' => $patches,
            'has_update' => $blocks !== [] || $unclosed,
            'unclosed' => $unclosed,
            'errors' => array_values(array_unique($errors)),
        ];
    }

    /**
     * @return array{0: array<int, array>, 1: ?string}
     */
    private function decodePatchPayload(string $payload, int $blockIndex): array
    {
        $blockLabel = '第 '.($blockIndex + 1).' 个变量块';
        $trimmed = trim($payload);
        if ($trimmed === '') {
            return [[], $blockLabel.'：JSONPatch 为空'];
        }

        $unfenced = preg_replace('/^```(?:json5?|jsonc)?[ \t]*\R/i', '', $trimmed) ?? $trimmed;
        $unfenced = preg_replace('/\R?```[ \t]*$/', '', $unfenced) ?? $unfenced;
        $unfenced = trim($unfenced);

        $candidates = [$unfenced];
        $first = strpos($unfenced, '[');
        $last = strrpos($unfenced, ']');
        if ($first !== false && $last !== false && $last > $first) {
            $candidates[] = substr($unfenced, $first, $last - $first + 1);
        }

        $lastError = 'JSONPatch 必须是 JSON 数组';
        foreach ($candidates as $candidate) {
            if (! str_starts_with(ltrim($candidate), '[')) {
                $lastError = 'JSONPatch 必须是 JSON 数组';
                continue;
            }
            $decoded = json_decode($candidate, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $lastError = 'JSON 解析失败：'.json_last_error_msg();

                continue;
            }
            if (! is_array($decoded) || ! array_is_list($decoded)) {
                $lastError = 'JSONPatch 必须是 JSON 数组';

                continue;
            }

            $normalized = [];
            foreach ($decoded as $opIndex => $operation) {
                $where = $blockLabel.'第 '.($opIndex + 1).' 条操作';
                if (! is_array($operation) || array_is_list($operation)) {
                    return [[], $where.'不是对象'];
                }
                if (! isset($operation['op']) || ! is_string($operation['op']) || trim($operation['op']) === '') {
                    return [[], $where.'缺少字符串 op'];
                }
                $op = strtolower(trim($operation['op']));
                if (! isset($operation['path']) && in_array($op, ['move', 'copy'], true) && isset($operation['to']) && is_string($operation['to'])) {
                    // 一些 MVU 提示词示例把 move 的目标写成 to，这里兼容。
                    $operation['path'] = $operation['to'];
                }
                if (! isset($operation['path']) || ! is_string($operation['path'])) {
                    return [[], $where.'缺少字符串 path'];
                }
                if ($op === 'delta' && (! array_key_exists('value', $operation) || (! is_int($operation['value']) && ! is_float($operation['value'])))) {
                    return [[], $where.'的 delta value 必须是数值'];
                }
                if (in_array($op, ['move', 'copy'], true) && (! isset($operation['from']) || ! is_string($operation['from']))) {
                    return [[], $where.'缺少字符串 from'];
                }
                $operation['op'] = $op;
                $normalized[] = $operation;
            }

            return [$normalized, null];
        }

        return [[], $blockLabel.'：'.$lastError];
    }

    /**
     * 把补丁应用到状态副本。在线对话使用宽松模式：路径缺失或 delta 目标不是数值时
     * 记录 warning 并跳过，不让一条坏补丁毁掉整轮回复和其余状态更新。
     * 角色卡 schema 预置但状态快照尚未包含的性癖经验节点，首次 delta 时按 0 自动创建。
     *
     * @return array{state:array, display:array<string,string>, warnings:array<int,string>, applied:int}
     */
    public function applyPatches(array $state, array $patches, bool $lenient = true): array
    {
        $working = $state;
        $display = [];
        $warnings = [];
        $applied = 0;

        foreach ($patches as $index => $operation) {
            if (! is_array($operation)) {
                $warnings[] = '第 '.($index + 1).' 条补丁不是对象';

                continue;
            }
            $op = strtolower(trim((string) ($operation['op'] ?? '')));
            $path = (string) ($operation['path'] ?? ($operation['to'] ?? ''));

            try {
                $segments = $this->parsePointer($path);
                if ($this->hasReadonlySegment($segments)) {
                    $warnings[] = '第 '.($index + 1).' 条补丁试图修改只读变量：'.$path;

                    continue;
                }

                $key = $this->displayKey($segments);
                $exists = false;
                $old = null;

                switch ($op) {
                    case 'replace':
                        $old = $this->getAt($working, $segments, $exists);
                        if (! $exists && ! $lenient) {
                            throw new RuntimeException('替换目标不存在：'.$path);
                        }
                        $value = $operation['value'] ?? null;
                        $this->setAt($working, $segments, $value, false);
                        $this->recordDisplay($display, $segments, $old, $exists, $value);
                        break;

                    case 'delta':
                        $old = $this->getAt($working, $segments, $exists);
                        $bootstrapped = false;
                        if (! $exists && $lenient && $this->isKinkExperiencePath($segments)) {
                            // 角色卡用 Zod 预置了 {经验:0, 等级:0}，但旧状态/首轮快照可能没有这些节点。
                            // 兼容 MVU 常见的首次 delta 激活：缺省从 0 起算，而不是判成坏补丁。
                            $this->seedKinkNode($working, $segments);
                            $old = 0;
                            $bootstrapped = true;
                        }
                        if ((! $exists && ! $bootstrapped) || (! is_int($old) && ! is_float($old))) {
                            $warnings[] = '第 '.($index + 1).' 条 delta 目标不存在或不是数值：'.$path;

                            continue 2;
                        }
                        $delta = $operation['value'];
                        $value = $old + $delta;
                        $this->setAt($working, $segments, $value, false);
                        $this->recordDisplay($display, $segments, $old, $exists, $value, (string) $delta);
                        break;

                    case 'add':
                    case 'insert':
                        $old = $this->getAt($working, $segments, $exists);
                        $value = $operation['value'] ?? null;
                        $lastSegment = $segments === [] ? '' : $segments[count($segments) - 1];
                        $insertMode = $segments !== []
                            && ($lastSegment === '-' || $this->numericIndex($lastSegment) !== null);
                        $this->setAt($working, $segments, $value, $insertMode);
                        $this->recordDisplay($display, $segments, $old, $exists, $value);
                        break;

                    case 'remove':
                        $removed = $this->removeAt($working, $segments, $exists);
                        if (! $exists) {
                            if (! $lenient) {
                                throw new RuntimeException('删除目标不存在：'.$path);
                            }
                            $warnings[] = '第 '.($index + 1).' 条 remove 目标不存在：'.$path;

                            continue 2;
                        }
                        $display[$key] = $this->formatValue($removed).' → （已删除）';
                        break;

                    case 'move':
                    case 'copy':
                        $fromSegments = $this->parsePointer((string) ($operation['from'] ?? ''));
                        if ($this->hasReadonlySegment($fromSegments)) {
                            $warnings[] = '第 '.($index + 1).' 条补丁读取了只读变量：'.$operation['from'];

                            continue 2;
                        }
                        $sourceExists = false;
                        $source = $this->getAt($working, $fromSegments, $sourceExists);
                        if (! $sourceExists) {
                            throw new RuntimeException('来源路径不存在：'.$operation['from']);
                        }
                        if ($op === 'move' && $this->isChildPath($fromSegments, $segments)) {
                            throw new RuntimeException('不能把节点移动到自己的子路径：'.$path);
                        }
                        if ($this->displayKey($fromSegments) === $key) {
                            // 同路径 move/copy 是 no-op；数组路径尤其不能再次 insert。
                            $display[$key] = '保持：'.$this->formatValue($source);
                            break;
                        }
                        if ($op === 'move' && $this->displayKey($fromSegments) !== $key) {
                            $this->removeAt($working, $fromSegments, $sourceExists);
                        }
                        $lastSegment = $segments === [] ? '' : $segments[count($segments) - 1];
                        $insertMode = $segments !== []
                            && ($lastSegment === '-' || $this->numericIndex($lastSegment) !== null);
                        $this->setAt($working, $segments, $source, $insertMode);
                        $display[$key] = ($op === 'move' ? '移入：' : '复制：').$this->formatValue($source);
                        break;

                    case 'test':
                        $old = $this->getAt($working, $segments, $exists);
                        if (! $exists || ! $this->valuesEqual($old, $operation['value'] ?? null)) {
                            throw new RuntimeException('test 断言失败：'.$path);
                        }
                        break;

                    default:
                        throw new RuntimeException('不支持的 JSONPatch 操作：'.$op);
                }

                $applied++;
            } catch (Throwable $error) {
                if (! $lenient) {
                    throw $error;
                }
                $warnings[] = '第 '.($index + 1).' 条补丁失败（'.($path !== '' ? $path : '根节点').'）：'.$error->getMessage();
            }
        }

        return [
            'state' => $working,
            'display' => $display,
            'warnings' => array_values(array_unique($warnings)),
            'applied' => $applied,
        ];
    }

    /** @return array<int, string> */
    private function parsePointer(string $path): array
    {
        if ($path === '') {
            return [];
        }
        if ($path[0] !== '/') {
            $path = '/'.$path;
        }
        $segments = explode('/', substr($path, 1));
        foreach ($segments as &$segment) {
            if (preg_match('/~(?![01])/', $segment)) {
                throw new RuntimeException('JSON Pointer 中存在无效的 ~ 转义：'.$path);
            }
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
        }
        unset($segment);

        return $segments;
    }

    /** @param array<int, string> $segments */
    private function hasReadonlySegment(array $segments): bool
    {
        foreach ($segments as $segment) {
            if ($segment !== '' && ($segment[0] === '_' || $segment[0] === '$')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $segments
     */
    private function getAt(array $root, array $segments, bool &$exists): mixed
    {
        $current = $root;
        $exists = true;
        foreach ($segments as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                $exists = false;

                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * @param array<int, string> $segments
     */
    private function setAt(array &$root, array $segments, mixed $value, bool $insert): void
    {
        if ($segments === []) {
            if (! is_array($value)) {
                throw new RuntimeException('根状态必须是对象或数组');
            }
            $root = $value;

            return;
        }

        $ref = &$root;
        $lastIndex = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if (! is_array($ref)) {
                $ref = [];
            }
            if ($index === $lastIndex) {
                if ($insert && array_is_list($ref) && $segment !== '-') {
                    $position = $this->numericIndex($segment) ?? count($ref);
                    $position = max(0, min($position, count($ref)));
                    array_splice($ref, $position, 0, [$value]);
                } elseif ($segment === '-') {
                    $ref[] = $value;
                } else {
                    $ref[$segment] = $value;
                }

                return;
            }
            if (! array_key_exists($segment, $ref) || ! is_array($ref[$segment])) {
                $ref[$segment] = [];
            }
            $ref = &$ref[$segment];
        }
    }

    /**
     * @param array<int, string> $segments
     */
    private function removeAt(array &$root, array $segments, bool &$exists): mixed
    {
        $exists = true;
        if ($segments === []) {
            $exists = false;

            return null;
        }

        $last = array_pop($segments);
        $ref = &$root;
        foreach ($segments as $segment) {
            if (! is_array($ref) || ! array_key_exists($segment, $ref)) {
                $exists = false;

                return null;
            }
            $ref = &$ref[$segment];
        }
        if (! is_array($ref) || ! array_key_exists($last, $ref)) {
            $exists = false;

            return null;
        }

        $removed = $ref[$last];
        if (array_is_list($ref) && $this->numericIndex($last) !== null) {
            array_splice($ref, (int) $last, 1);
        } else {
            unset($ref[$last]);
        }

        return $removed;
    }

    private function numericIndex(string $segment): ?int
    {
        return preg_match('/^(?:0|[1-9]\d*)$/', $segment) ? (int) $segment : null;
    }

    /** @param array<int, string> $segments */
    private function isKinkExperiencePath(array $segments): bool
    {
        return count($segments) === 5
            && $segments[0] === '主角'
            && $segments[1] === '快感状态'
            && $segments[2] === '性癖'
            && $segments[3] !== ''
            && $segments[4] === '经验';
    }

    /**
     * 补齐角色卡 schema 本来会预置的性癖节点，保留已有字段和兄弟数据。
     *
     * @param  array<int, string>  $segments
     */
    private function seedKinkNode(array &$root, array $segments): void
    {
        $parentSegments = array_slice($segments, 0, -1);
        $exists = false;
        $node = $this->getAt($root, $parentSegments, $exists);
        if (! $exists || ! is_array($node)) {
            $node = [];
        }
        if (! array_key_exists('经验', $node)) {
            $node['经验'] = 0;
        }
        if (! array_key_exists('等级', $node)) {
            $node['等级'] = 0;
        }
        $this->setAt($root, $parentSegments, $node, false);
    }

    /** @param array<int, string> $source @param array<int, string> $destination */
    private function isChildPath(array $source, array $destination): bool
    {
        if (count($source) >= count($destination)) {
            return false;
        }
        foreach ($source as $index => $segment) {
            if (($destination[$index] ?? null) !== $segment) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int, string> $segments */
    private function displayKey(array $segments): string
    {
        return $segments === [] ? '根节点' : implode('.', $segments);
    }

    /** @param array<string, string> $display @param array<int, string> $segments */
    private function recordDisplay(array &$display, array $segments, mixed $old, bool $hadOld, mixed $new, ?string $delta = null): void
    {
        if ($hadOld && $this->valuesEqual($old, $new) && $delta === null) {
            return;
        }
        $oldText = $hadOld ? $this->formatValue($old) : '∅';
        $newText = $this->formatValue($new);
        if ($delta !== null) {
            $suffix = '（'.((float) $delta >= 0 ? '+' : '').$delta.'）';
        } else {
            $suffix = '';
        }
        $display[$this->displayKey($segments)] = $oldText.' → '.$newText.$suffix;
    }

    private function valuesEqual(mixed $left, mixed $right): bool
    {
        return $left == $right;
    }

    private function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

            return mb_strlen($value) > 160 ? mb_substr($value, 0, 158).'…' : $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = array_map(fn (mixed $item): string => $this->formatValue($item), $value);
                $joined = implode('、', $parts);

                return mb_strlen($joined) > 160 ? mb_substr($joined, 0, 158).'…' : $joined;
            }
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

            return mb_strlen($json) > 160 ? mb_substr($json, 0, 158).'…' : $json;
        }

        return (string) $value;
    }

    /**
     * 读取某条已存在消息的 MVU 内容。新消息的正文已经清理，补丁保存在 meta.mvu；
     * 旧消息或外部导入消息则回退为直接解析原始正文。
     *
     * @return array{body:string,analysis:string,patches:array<int,array>,has_update:bool,unclosed:bool,errors:array<int,string>}
     */
    public function parseStoredMessage(ChatMessage $message): array
    {
        $raw = (string) $message->content;
        $meta = is_array($message->meta) ? $message->meta : [];
        $mvu = is_array($meta['mvu'] ?? null) ? $meta['mvu'] : null;
        $parsed = $this->parse($raw);

        if ($mvu !== null && isset($mvu['patches']) && is_array($mvu['patches']) && ! $parsed['has_update']) {
            // meta.warnings 记录的是生成当轮的旧代码结果，可能包含已被兼容逻辑解决的
            // “delta 目标不存在”等应用警告。展示时由 applyPatches 按当前代码重新计算，
            // 这里只保留真正的解析错误。
            $parseError = trim((string) ($mvu['parse_error'] ?? ''));

            return [
                'body' => $raw,
                'analysis' => (string) ($mvu['analysis'] ?? ''),
                'patches' => $mvu['patches'],
                'has_update' => true,
                'unclosed' => false,
                'errors' => $parseError === '' ? [] : [$parseError],
            ];
        }

        return $parsed;
    }

    public function messageBody(ChatMessage $message): string
    {
        return $this->parseStoredMessage($message)['body'];
    }

    /**
     * 在保存 AI 回复前调用：解析并应用本轮补丁，返回清理后的正文与待写入 meta。
     *
     * @return array{body:string,has_update:bool,meta:?array,state:?array,display:array<string,string>}
     */
    public function prepareAssistantReply(ChatSession $session, string $raw): array
    {
        $parsed = $this->parse($raw);
        if (! $parsed['has_update']) {
            return ['body' => $parsed['body'], 'has_update' => false, 'meta' => null, 'state' => null, 'display' => []];
        }

        $state = $this->stateForSession($session);
        $result = $this->applyPatches($state, $parsed['patches']);
        $warnings = array_values(array_unique(array_merge($parsed['errors'], $result['warnings'])));
        $meta = [
            'has_update' => true,
            'analysis' => $parsed['analysis'],
            'patches' => $parsed['patches'],
            'warnings' => $warnings,
            'applied' => $result['applied'],
        ];
        if ($parsed['errors'] !== []) {
            $meta['parse_error'] = implode('；', $parsed['errors']);
        }

        return [
            'body' => $parsed['body'],
            'has_update' => true,
            'meta' => $meta,
            'state' => $result['state'],
            'display' => $result['display'],
        ];
    }

    public function stateForSession(ChatSession $session): array
    {
        return $this->replaySession($session)['state'];
    }

    /**
     * 一次重放同时拿到当前状态和最近一轮变化，供 PromptAssemblyService 使用。
     *
     * @return array{state:array,display:array<string,string>,last_message_id:?int}
     */
    public function stateAndDisplayForSession(ChatSession $session): array
    {
        return $this->replaySession($session);
    }

    public function displayForSession(ChatSession $session): array
    {
        return $this->replaySession($session)['display'];
    }

    /**
     * 从头重放当前会话所有助手消息。状态不依赖独立状态表：
     * 每条助手消息的 meta.mvu 保存当轮补丁，按顺序重放即可还原任意轮次状态。
     * 因此重新生成 / 撤回天然回滚，也没有额外迁移依赖。
     *
     * @return array{state:array,display:array<string,string>,last_message_id:?int}
     */
    public function replaySession(ChatSession $session, ?Collection $messages = null): array
    {
        $state = $this->initialStateForSession($session);
        $display = [];
        $lastMessageId = null;

        $messages ??= $session->messages()->orderBy('id')->get();
        foreach ($messages as $message) {
            if ($message->role !== 'assistant' || $message->status === 'failed') {
                continue;
            }
            $parsed = $this->parseStoredMessage($message);
            if (! $parsed['has_update']) {
                continue;
            }
            $result = $this->applyPatches($state, $parsed['patches']);
            $state = $result['state'];
            $display = $result['display'];
            $lastMessageId = $message->id;
        }

        return [
            'state' => $state,
            'display' => $display,
            'last_message_id' => $lastMessageId,
        ];
    }

    public function rebuildSessionState(ChatSession $session): array
    {
        return $this->replaySession($session)['state'];
    }

    /**
     * 读取会话绑定的 [initvar] / <initvar> 初始变量。
     * 只支持 MVU ZOD 常见的简单 YAML/JSON；复杂 YAML 特性不保证完整支持。
     */
    public function initialStateForSession(ChatSession $session): array
    {
        $state = [];
        $bookIds = is_array($session->world_book_ids) ? $session->world_book_ids : [];
        $character = $session->character;
        if ($character) {
            if ($character->default_world_book_id) {
                $bookIds[] = $character->default_world_book_id;
            }
            $bookIds = array_merge($bookIds, $character->worldBooks()->pluck('world_books.id')->all());
        }
        $bookIds = array_values(array_unique(array_filter($bookIds, 'is_numeric')));

        if ($bookIds !== []) {
            $entries = WorldBookEntry::query()
                ->whereIn('world_book_id', $bookIds)
                ->orderBy('sort_order')
                ->orderBy('uid')
                ->get();
            foreach ($entries as $entry) {
                $comment = (string) $entry->comment;
                $content = (string) $entry->content;
                $isInit = preg_match('/\[initvar\]|initial.?variables/i', $comment)
                    || preg_match('/^\s*(?:@@initial_variables|\[InitialVariables\])/im', $content)
                    || preg_match('/<initvar\b/i', $content);
                if (! $isInit) {
                    continue;
                }
                $partial = $this->parseInitVar($content);
                if ($partial !== []) {
                    $state = array_replace_recursive($state, $partial);
                }
            }
        }

        $greeting = (string) ($character?->first_mes ?? '');
        if (preg_match('/<initvar\b[^>]*>([\s\S]*?)<\/initvar\s*>/i', $greeting, $matches)) {
            $partial = (new YamlLiteParser())->parse($matches[1]);
            if ($partial !== []) {
                $state = array_replace_recursive($state, $partial);
            }
        }

        return $state;
    }

    public function parseInitVar(string $content): array
    {
        try {
            $text = trim($content);
            $text = preg_replace('/^(?:@@[^\r\n]*\R)+/m', '', $text) ?? $text;
            $text = preg_replace('/^\s*(?:\[InitialVariables\]|\[initvar\])\s*/i', '', $text) ?? $text;
            if (preg_match('/<initvar\b[^>]*>([\s\S]*?)<\/initvar\s*>/i', $text, $matches)) {
                $text = $matches[1];
            }

            return (new YamlLiteParser())->parse($text);
        } catch (Throwable $error) {
            return [];
        }
    }

    /**
     * 给消息接口批量准备状态快照。只重放一次历史，不在每条消息上重放。
     *
     * @param Collection<int, ChatMessage> $pageMessages
     * @return array<int, array{body:string,mvu:?array}>
     */
    public function decorateMessages(ChatSession $session, Collection $pageMessages): array
    {
        if ($pageMessages->isEmpty()) {
            return [];
        }

        $pageIds = [];
        foreach ($pageMessages as $message) {
            $pageIds[(int) $message->id] = true;
        }
        $maxId = max(array_keys($pageIds));
        $state = $this->initialStateForSession($session);

        $all = $session->messages()->where('id', '<=', $maxId)->orderBy('id')->get();
        $decorated = [];
        foreach ($all as $message) {
            if ($message->role !== 'assistant' || $message->status === 'failed') {
                continue;
            }
            $parsed = $this->parseStoredMessage($message);
            $summary = [
                'body' => $parsed['body'],
                'mvu' => null,
            ];

            if ($parsed['has_update']) {
                $result = $this->applyPatches($state, $parsed['patches']);
                $state = $result['state'];
                $warnings = array_values(array_unique(array_merge($parsed['errors'], $result['warnings'])));
                $summary['mvu'] = [
                    'has_update' => true,
                    'analysis' => $parsed['analysis'],
                    'patches' => $parsed['patches'],
                    'warnings' => $warnings,
                    'applied' => $result['applied'],
                    'display' => $result['display'],
                    'state_after' => $this->clientState($state),
                ];
                if ($parsed['errors'] !== []) {
                    $summary['mvu']['parse_error'] = implode('；', $parsed['errors']);
                }
            } elseif ($state !== []) {
                // 模型本轮没有输出变量块时，仍下发上一轮状态，保证角色档案连续显示。
                $summary['mvu'] = [
                    'has_update' => false,
                    'analysis' => '',
                    'patches' => [],
                    'warnings' => [],
                    'applied' => 0,
                    'display' => [],
                    'state_after' => $this->clientState($state),
                    'carried_forward' => true,
                ];
            }

            if (isset($pageIds[(int) $message->id])) {
                $decorated[(int) $message->id] = $summary;
            }
        }

        return $decorated;
    }

    /** 下发给前端的状态快照去掉 MVU 的 $ 隐藏变量。 */
    public function clientState(array $state): array
    {
        $result = [];
        foreach ($state as $key => $value) {
            if (is_string($key) && str_starts_with($key, '$')) {
                continue;
            }
            $result[$key] = is_array($value) ? $this->clientState($value) : $value;
        }

        return $result;
    }

    /** 给模型的当前状态去掉 $ 隐藏变量；_ 只读常量仍能看到。 */
    public function promptState(array $state): array
    {
        return $this->clientState($state);
    }

    public function formatPromptState(array $state): string
    {
        $visible = $this->promptState($state);
        if ($visible === []) {
            return '{}';
        }

        return json_encode($visible, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
    }

    public function promptStateBlock(array $state): string
    {
        return "<status_current_variable>\n".$this->formatPromptState($state)."\n</status_current_variable>";
    }

    /**
     * 渲染卡片世界书中常见的 MVU 变量宏。不是完整 EJS，但覆盖最常见的读取与展示入口。
     */
    public function renderPromptMacros(string $text, array $state, array $display = []): string
    {
        if ($text === '' || (! str_contains($text, '{{') && ! str_contains($text, '<%'))) {
            return $text;
        }

        $stateJson = $this->formatPromptState($state);
        $displayJson = $this->formatPromptState($display);
        $text = str_replace(
            ['{{stat_data}}', '{{display_data}}'],
            [$stateJson, $displayJson],
            $text,
        );

        return preg_replace_callback(
            '/\{\{\s*(?:format_message_variable|get_message_variable|format_message_variables|get_message_variables|format_variable|getvar)::\s*([^}]+?)\s*\}\}/u',
            function (array $match) use ($state, $display): string {
                $path = trim($match[1]);
                $root = $state;
                if (str_starts_with($path, 'display_data')) {
                    $root = $display;
                    $path = ltrim(substr($path, strlen('display_data')), '.');
                } elseif (str_starts_with($path, 'stat_data')) {
                    $path = ltrim(substr($path, strlen('stat_data')), '.');
                }
                $path = preg_replace('/\[[\'"]?([^\]\'"]+)[\'"]?\]/u', '.$1', $path) ?? $path;
                $segments = array_values(array_filter(explode('.', trim($path, '. ')), fn (string $segment): bool => $segment !== ''));
                if ($segments === []) {
                    return $this->formatPromptState($root);
                }

                $value = $root;
                foreach ($segments as $segment) {
                    if (! is_array($value) || ! array_key_exists($segment, $value)) {
                        return '';
                    }
                    $value = $value[$segment];
                }
                if (is_array($value)) {
                    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
                }
                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }

                return $value === null ? '' : (string) $value;
            },
            $text,
        ) ?? $text;
    }
}
