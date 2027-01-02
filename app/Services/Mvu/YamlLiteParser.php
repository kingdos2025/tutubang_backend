<?php

namespace App\Services\Mvu;

/**
 * 只覆盖 MVU [initvar] 常用的 YAML 子集：缩进映射、列表、标量、行内数组/对象。
 * 不依赖 symfony/yaml，避免为了一个初始化入口增加整包依赖。
 * 支持 JSON（含代码块）原样解析；块标量（| / >）只保留常见文本场景。
 */
class YamlLiteParser
{
    /** @return array<string|int, mixed> */
    public function parse(string $input): array
    {
        $text = trim($input);
        if ($text === '') {
            return [];
        }

        $text = preg_replace('/^```[a-zA-Z0-9_-]*[ \t]*\R/', '', $text) ?? $text;
        $text = preg_replace('/\R?```[ \t]*$/', '', $text) ?? $text;
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $first = ltrim($text)[0] ?? '';
        if ($first === '{' || $first === '[') {
            $json = json_decode($text, true);
            if (is_array($json)) {
                return $json;
            }
        }

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            if (trim($raw) === '' || preg_match('/^\s*#/', $raw)) {
                continue;
            }
            if (preg_match('/^\s*(?:---|\.\.\.)\s*$/', $raw)) {
                continue;
            }
            $raw = str_replace("\t", '  ', $raw);
            $indent = strlen($raw) - strlen(ltrim($raw, ' '));
            $lines[] = ['indent' => $indent, 'text' => rtrim(ltrim($raw, ' '))];
        }

        if ($lines === []) {
            return [];
        }

        $index = 0;
        $value = $this->parseBlock($lines, $index, $lines[0]['indent']);

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<int, array{indent:int,text:string}> $lines
     */
    private function parseBlock(array $lines, int &$index, int $indent): mixed
    {
        if (! isset($lines[$index])) {
            return null;
        }
        if (preg_match('/^-(?:\s+|$)/', $lines[$index]['text'])) {
            return $this->parseSequence($lines, $index, $indent);
        }

        return $this->parseMapping($lines, $index, $indent);
    }

    /**
     * @param array<int, array{indent:int,text:string}> $lines
     * @return array<string, mixed>
     */
    private function parseMapping(array $lines, int &$index, int $indent): array
    {
        $map = [];
        $count = count($lines);

        while ($index < $count && $lines[$index]['indent'] === $indent) {
            $text = $lines[$index]['text'];
            if (preg_match('/^-(?:\s+|$)/', $text)) {
                break;
            }
            $pair = $this->splitKeyValue($text);
            if ($pair === null) {
                $index++;
                continue;
            }
            [$key, $rest] = $pair;
            $index++;

            if (in_array($rest, ['|', '>'], true)) {
                $parts = [];
                while ($index < $count && $lines[$index]['indent'] > $indent) {
                    $parts[] = $lines[$index]['text'];
                    $index++;
                }
                $map[$key] = $rest === '|' ? implode("\n", $parts) : implode(' ', $parts);
                continue;
            }

            if ($rest === '') {
                if ($index < $count && $lines[$index]['indent'] > $indent) {
                    $map[$key] = $this->parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $map[$key] = null;
                }
                continue;
            }

            $map[$key] = $this->parseScalar($rest);
        }

        return $map;
    }

    /**
     * @param array<int, array{indent:int,text:string}> $lines
     * @return array<int, mixed>
     */
    private function parseSequence(array $lines, int &$index, int $indent): array
    {
        $list = [];
        $count = count($lines);

        while ($index < $count && $lines[$index]['indent'] === $indent && preg_match('/^-(?:\s+|$)/', $lines[$index]['text'])) {
            $rest = trim(substr($lines[$index]['text'], 1));
            $index++;

            if ($rest === '') {
                if ($index < $count && $lines[$index]['indent'] > $indent) {
                    $list[] = $this->parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $list[] = null;
                }
                continue;
            }

            $pair = $this->splitKeyValue($rest);
            if ($pair === null) {
                $list[] = $this->parseScalar($rest);
                continue;
            }

            // "- key: value" 形式：当前项是映射，后续同缩进键值并入同一项。
            [$key, $valueText] = $pair;
            $entry = [];
            if ($valueText === '') {
                if ($index < $count && $lines[$index]['indent'] > $indent) {
                    $entry[$key] = $this->parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $entry[$key] = null;
                }
            } else {
                $entry[$key] = $this->parseScalar($valueText);
            }

            if ($index < $count && $lines[$index]['indent'] > $indent && ! preg_match('/^-(?:\s+|$)/', $lines[$index]['text'])) {
                $extra = $this->parseBlock($lines, $index, $lines[$index]['indent']);
                if (is_array($extra)) {
                    $entry = array_merge($entry, $extra);
                }
            }
            $list[] = $entry;
        }

        return $list;
    }

    /** @return array{0:string,1:string}|null */
    private function splitKeyValue(string $text): ?array
    {
        if (! preg_match('/^([^:]+):(?:\s+(.*))?$/', $text, $matches)) {
            return null;
        }
        $key = trim($matches[1]);
        if ($key === '') {
            return null;
        }
        $key = trim($key, "\"'");

        return [$key, trim($matches[2] ?? '')];
    }

    private function parseScalar(string $text): mixed
    {
        $text = trim($this->stripInlineComment($text));
        if ($text === '') {
            return '';
        }

        if ($text[0] === '"' && str_ends_with($text, '"')) {
            $decoded = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }
        if ($text[0] === "'" && str_ends_with($text, "'") && strlen($text) >= 2) {
            return str_replace("''", "'", substr($text, 1, -1));
        }

        $lower = strtolower($text);
        if (in_array($lower, ['null', '~'], true)) {
            return null;
        }
        if (in_array($lower, ['true', 'false'], true)) {
            return $lower === 'true';
        }
        if (preg_match('/^[-+]?(?:\d+\.\d*|\d*\.\d+|\d+)(?:[eE][-+]?\d+)?$/', $text)) {
            return str_contains($text, '.') || stripos($text, 'e') !== false
                ? (float) $text
                : (int) $text;
        }

        if (($text[0] === '[' && str_ends_with($text, ']')) || ($text[0] === '{' && str_ends_with($text, '}'))) {
            $decoded = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
            if ($text[0] === '[') {
                $parts = $this->splitInlineList(substr($text, 1, -1));

                return array_map(fn (string $part): mixed => $this->parseScalar($part), $parts);
            }
        }

        return $text;
    }

    private function stripInlineComment(string $text): string
    {
        $quote = null;
        $escaped = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === '\\' && $quote === '"') {
                $escaped = true;
                continue;
            }
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                continue;
            }
            if ($char === '#' && ($i === 0 || ctype_space($text[$i - 1]))) {
                return rtrim(substr($text, 0, $i));
            }
        }

        return $text;
    }

    /** @return array<int, string> */
    private function splitInlineList(string $text): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $quote = null;
        $escaped = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($escaped) {
                $buffer .= $char;
                $escaped = false;
                continue;
            }
            if ($char === '\\' && $quote === '"') {
                $buffer .= $char;
                $escaped = true;
                continue;
            }
            if ($quote !== null) {
                $buffer .= $char;
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $buffer .= $char;
                continue;
            }
            if ($char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ']' || $char === '}') {
                $depth--;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        if (trim($buffer) !== '') {
            $parts[] = $buffer;
        }

        return array_values(array_filter(array_map('trim', $parts), fn (string $part): bool => $part !== ''));
    }
}
