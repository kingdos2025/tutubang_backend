<?php

namespace App\Services;

use App\Models\Character;
use App\Models\WorldBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * 角色卡文件导入服务（对齐 SillyTavern 角色卡格式）。
 *
 * 支持：
 * - PNG 角色卡：读取 tEXt / iTXt 中的 ccv3（优先）与 chara 元数据（base64 JSON），并把原 PNG 保存为角色图片；
 * - JSON 角色卡：Chara Card V1（根字段）/ V2 / V3（data 包装）。
 *
 * 当角色卡内嵌 character_book 时，会同步创建世界书并绑定为角色的默认世界书（与 SillyTavern 导入行为一致）。
 */
class CharacterCardImportService
{
    public function __construct(protected WorldBookImportService $worldBooks) {}

    /**
     * 从原始文件内容导入角色卡。
     *
     * @param  string|null  $avatarRaw  可选：独立上传的头像图片二进制内容（配合 JSON 卡内容使用）
     * @param  string|null  $avatarExt  头像扩展名（png / jpg / webp）；PNG 角色卡始终保存原 PNG 为头像
     * @return array{character: Character, world_book: ?WorldBook, entries_count: int}
     */
    public function importFromRaw(string $raw, bool $isPng, ?string $originalName, ?int $creatorId, ?int $tenantId, ?string $overrideName = null, ?string $avatarRaw = null, ?string $avatarExt = null): array
    {
        $decoded = $isPng ? $this->extractCardFromPng($raw) : $this->decodeJson($raw);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException(
                $isPng
                    ? 'PNG 中未找到有效的角色卡数据（chara / ccv3 元数据块）'
                    : '无法解析角色卡 JSON，请确认文件格式正确'
            );
        }

        $normalized = $this->normalizeCard($decoded, $overrideName, $originalName);
        $fields = $normalized['fields'];
        $characterBook = $normalized['character_book'];

        $avatarPath = null;
        if ($isPng) {
            $avatarBytes = $raw;
            $avatarExtension = 'png';
        } elseif (is_string($avatarRaw) && $avatarRaw !== '') {
            $avatarBytes = $avatarRaw;
            $avatarExtension = $this->normalizeAvatarExtension($avatarExt);
        } else {
            $avatarBytes = null;
            $avatarExtension = null;
        }

        if ($avatarBytes !== null && $avatarExtension !== null) {
            $avatarFile = Str::uuid()->toString().'.'.$avatarExtension;
            $dir = storage_path('app/characters');
            File::ensureDirectoryExists($dir);
            $avatarPath = $dir.DIRECTORY_SEPARATOR.$avatarFile;
            if (@file_put_contents($avatarPath, $avatarBytes) === false) {
                throw new InvalidArgumentException('无法保存角色卡图片，请稍后重试');
            }
            // 存相对路径，前端 / 导出逻辑按当前 API 域名解析，避免部署域名或协议变化导致图片失效。
            $avatarUrl = '/api/v1/media/characters/'.$avatarFile;
            $fields['avatar_url'] = $avatarUrl;
            $fields['cover_url'] = $avatarUrl;
        }

        try {
            $result = DB::transaction(function () use ($fields, $characterBook, $creatorId, $tenantId): array {
                $character = Character::create($fields + [
                    'tenant_id' => $tenantId,
                    'creator_id' => $creatorId,
                    'source' => 'import',
                ]);

                $book = null;
                $entriesCount = 0;

                if (is_array($characterBook) && ! empty($characterBook['entries']) && is_array($characterBook['entries'])) {
                    $bookName = isset($characterBook['name']) && is_string($characterBook['name']) && trim($characterBook['name']) !== ''
                        ? trim($characterBook['name'])
                        : $fields['name'].' 的世界书';

                    $imported = $this->worldBooks->importDecoded(
                        $characterBook,
                        $bookName,
                        $creatorId,
                        $tenantId,
                        ['name' => mb_substr($bookName, 0, 191)],
                    );
                    $book = $imported['book'];
                    $entriesCount = $imported['entries_count'];

                    $character->default_world_book_id = $book->id;
                    $character->save();
                    $character->worldBooks()->syncWithoutDetaching([$book->id]);
                }

                return [
                    'character' => $character->fresh(['tags', 'creator']),
                    'world_book' => $book,
                    'entries_count' => $entriesCount,
                ];
            });
        } catch (Throwable $e) {
            if ($avatarPath !== null && is_file($avatarPath)) {
                @unlink($avatarPath);
            }
            throw $e;
        }

        return $result;
    }

    private function normalizeAvatarExtension(?string $extension): string
    {
        return match (strtolower((string) $extension)) {
            'png' => 'png',
            'jpg', 'jpeg' => 'jpg',
            'webp' => 'webp',
            default => throw new InvalidArgumentException('不支持的图片格式（仅支持 PNG / JPEG / WebP）'),
        };
    }

    /** @return array<string, mixed>|null */
    private function decodeJson(string $raw): ?array
    {
        $raw = $this->stripBom($raw);
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * 把解码后的卡片结构规整成数据库字段。
     *
     * @return array{fields: array<string, mixed>, character_book: ?array<string, mixed>}
     */
    public function normalizeCard(array $decoded, ?string $overrideName = null, ?string $originalName = null): array
    {
        $hasData = isset($decoded['data']) && is_array($decoded['data']);
        $payload = $hasData ? $decoded['data'] : $decoded;

        $knownKeys = [
            'name', 'description', 'personality', 'scenario', 'first_mes', 'mes_example',
            'creator_notes', 'system_prompt', 'post_history_instructions', 'alternate_greetings', 'tags',
        ];
        if (! array_intersect($knownKeys, array_keys($payload))) {
            throw new InvalidArgumentException('不是有效的角色卡文件：缺少 name / description 等字段');
        }

        $name = $this->scalarText($payload['name'] ?? null);
        if ($name === null || trim($name) === '') {
            $fallback = $overrideName ?? $originalName ?? '';
            $name = trim((string) $fallback) !== '' ? trim((string) $fallback) : '未命名角色';
        }

        $tagsRaw = [];
        $tagsSource = $payload['tags'] ?? [];
        if (is_string($tagsSource)) {
            $tagsSource = preg_split('/\s*,\s*/u', $tagsSource) ?: [];
        }
        if (is_array($tagsSource)) {
            foreach ($tagsSource as $tag) {
                if (is_string($tag) || is_numeric($tag)) {
                    $tagText = trim((string) $tag);
                    if ($tagText !== '') {
                        $tagsRaw[] = mb_substr($tagText, 0, 100);
                    }
                }
            }
        }
        $tagsRaw = array_values(array_unique($tagsRaw));

        $greetings = [];
        if (isset($payload['alternate_greetings']) && is_array($payload['alternate_greetings'])) {
            foreach ($payload['alternate_greetings'] as $greeting) {
                if (is_string($greeting) && trim($greeting) !== '') {
                    $greetings[] = $greeting;
                }
            }
        }

        $nsfw = $this->bool($payload['nsfw'] ?? false);
        foreach ($tagsRaw as $tag) {
            if (strtolower($tag) === 'nsfw') {
                $nsfw = true;
                break;
            }
        }

        $spec = $this->scalarText($decoded['spec'] ?? null);
        if ($spec === null || $spec === '') {
            $spec = $hasData ? 'chara_card_v2' : 'chara_card_v1';
        }
        $specVersion = $this->scalarText($decoded['spec_version'] ?? null);
        if ($specVersion === null || $specVersion === '') {
            $specVersion = $hasData ? '2.0' : '1.0';
        }

        $language = $this->scalarText($payload['language'] ?? null);
        if ($language === null || $language === '') {
            $language = 'zh';
        }

        $fields = [
            'name' => mb_substr(trim($name), 0, 191),
            'description' => $this->nullableText($payload['description'] ?? null),
            'creator_notes' => $this->nullableText($payload['creator_notes'] ?? null),
            'personality' => $this->nullableText($payload['personality'] ?? null),
            'scenario' => $this->nullableText($payload['scenario'] ?? null),
            'first_mes' => $this->nullableText($payload['first_mes'] ?? null),
            'mes_example' => $this->nullableText($payload['mes_example'] ?? null),
            'system_prompt' => $this->nullableText($payload['system_prompt'] ?? null),
            'post_history_instructions' => $this->nullableText($payload['post_history_instructions'] ?? null),
            'alternate_greetings' => $greetings ?: null,
            'tags_raw' => $tagsRaw ?: null,
            'character_version' => ($v = $this->scalarText($payload['character_version'] ?? null)) === null ? null : mb_substr($v, 0, 64),
            'spec' => mb_substr($spec, 0, 32),
            'spec_version' => mb_substr($specVersion, 0, 32),
            'nsfw' => $nsfw,
            'language' => mb_substr($language, 0, 32),
            'status' => 'draft',
            'visibility' => 'private',
            'avatar_url' => $this->urlOrNull($payload['avatar_url'] ?? null),
            'cover_url' => $this->urlOrNull($payload['cover_url'] ?? null),
        ];

        $characterBook = null;
        if (isset($payload['character_book']) && is_array($payload['character_book'])) {
            $characterBook = $payload['character_book'];
        }

        return ['fields' => $fields, 'character_book' => $characterBook];
    }

    /**
     * 从 PNG 字节流读取内嵌角色卡（tEXt / iTXt 的 ccv3 优先，其次 chara / character）。
     *
     * @return array<string, mixed>|null
     */
    public function extractCardFromPng(string $raw): ?array
    {
        if (strlen($raw) < 8 || substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return null;
        }

        $length = strlen($raw);
        $offset = 8;
        $chunks = [];

        while ($offset + 8 <= $length) {
            $unpacked = unpack('Nlen', substr($raw, $offset, 4));
            $chunkLength = (int) ($unpacked['len'] ?? 0);
            $type = substr($raw, $offset + 4, 4);
            $dataOffset = $offset + 8;

            if ($chunkLength < 0 || $dataOffset + $chunkLength + 4 > $length) {
                break;
            }

            if ($type === 'tEXt' || $type === 'iTXt') {
                $data = substr($raw, $dataOffset, $chunkLength);
                $parsed = $this->decodePngTextChunk($type, $data);
                if ($parsed !== null) {
                    $chunks[] = $parsed;
                }
            }

            $offset = $dataOffset + $chunkLength + 4;
            if ($type === 'IEND') {
                break;
            }
        }

        foreach (['ccv3', 'chara', 'character'] as $keyword) {
            foreach ($chunks as $chunk) {
                if (strtolower($chunk['keyword']) !== $keyword) {
                    continue;
                }
                $decoded = $this->decodeCardText($chunk['text']);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return null;
    }

    /** @return array{keyword: string, text: string}|null */
    private function decodePngTextChunk(string $type, string $data): ?array
    {
        if ($type === 'tEXt') {
            $pos = strpos($data, "\0");
            if ($pos === false) {
                return null;
            }

            return ['keyword' => substr($data, 0, $pos), 'text' => substr($data, $pos + 1)];
        }

        // iTXt: keyword\0 compressionFlag(1) compressionMethod(1) languageTag\0 translatedKeyword\0 text
        $pos = strpos($data, "\0");
        if ($pos === false) {
            return null;
        }
        $keyword = substr($data, 0, $pos);
        $rest = substr($data, $pos + 1);
        if (strlen($rest) < 2) {
            return null;
        }
        $compressionFlag = ord($rest[0]);
        $rest = substr($rest, 2);
        $langEnd = strpos($rest, "\0");
        if ($langEnd === false) {
            return null;
        }
        $rest = substr($rest, $langEnd + 1);
        $translatedEnd = strpos($rest, "\0");
        if ($translatedEnd === false) {
            return null;
        }
        $text = substr($rest, $translatedEnd + 1);
        if ($compressionFlag === 1) {
            $inflated = @gzuncompress($text);
            if ($inflated === false) {
                $inflated = @gzinflate($text);
            }
            if ($inflated === false) {
                return null;
            }
            $text = $inflated;
        }

        return ['keyword' => $keyword, 'text' => $text];
    }

    /** @return array<string, mixed>|null */
    private function decodeCardText(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if ($text[0] === '{') {
            $json = json_decode($text, true);

            return is_array($json) ? $json : null;
        }
        $base64 = preg_replace('/\s+/', '', $text);
        $decoded = base64_decode((string) $base64, true);
        if ($decoded === false) {
            return null;
        }
        $json = json_decode($this->stripBom($decoded), true);

        return is_array($json) ? $json : null;
    }

    private function stripBom(string $text): string
    {
        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
    }

    private function scalarText(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    private function nullableText(mixed $value): ?string
    {
        $text = $this->scalarText($value);
        if ($text === null) {
            return null;
        }

        return trim($text) === '' ? null : $text;
    }

    private function urlOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 500) {
            return null;
        }
        if (! preg_match('#^(https?://|/)#i', $value)) {
            return null;
        }

        return $value;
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
}
