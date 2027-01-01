<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\User;
use App\Models\WorldBook;
use App\Models\WorldBookEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CharacterCardImportTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> 测试期间写入 storage 的头像文件，结束时清理 */
    private array $avatarFiles = [];

    /** @var array<int, string> 测试上传用的临时文件，结束时清理 */
    private array $tempUploads = [];

    protected function tearDown(): void
    {
        foreach ($this->avatarFiles as $file) {
            $path = storage_path('app/characters').DIRECTORY_SEPARATOR.$file;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach ($this->tempUploads as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    /**
     * 本机环境 tmpfile() 可能不可用，改用 tempnam() 创建真实上传临时文件。
     * 注意：测试里禁止使用 UploadedFile::fake()->createWithContent()（内部依赖 tmpfile）。
     */
    private function fakeUpload(string $name, string $content, ?string $mime = null): UploadedFile
    {
        $path = @tempnam(sys_get_temp_dir(), 'cardtest_');
        if ($path === false) {
            $path = @tempnam(storage_path('framework'), 'cardtest_');
        }
        if ($path === false) {
            throw new \RuntimeException('无法创建测试上传临时文件');
        }
        file_put_contents($path, $content);
        $this->tempUploads[] = $path;

        return new UploadedFile($path, $name, $mime, null, true);
    }

    private function cardPayload(): array
    {
        return [
            'spec' => 'chara_card_v3',
            'spec_version' => '3.0',
            'data' => [
                'name' => '压缩导入测试角色',
                'description' => '测试用角色描述',
                'first_mes' => '你好',
                'alternate_greetings' => ['另一个开场白'],
                'tags' => ['测试', '角色卡'],
                'character_book' => [
                    'name' => '测试内嵌世界书',
                    'entries' => [
                        [
                            'keys' => ['关键词一'],
                            'content' => '第一条世界书内容',
                            'enabled' => true,
                            'insertion_order' => 1,
                        ],
                        [
                            'keys' => ['关键词二'],
                            'content' => '第二条世界书内容',
                            'enabled' => true,
                            'insertion_order' => 2,
                        ],
                    ],
                ],
            ],
        ];
    }

    private function makeAvatarUpload(): UploadedFile
    {
        // 1x1 白色 JPEG，真实图片字节，保证 mimetypes / getMimeType 校验能识别为 image/jpeg
        $jpeg = base64_decode(
            '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0a'
            .'HBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAA'
            .'AAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==',
            true
        );

        return $this->fakeUpload('avatar.jpg', $jpeg, 'image/jpeg');
    }

    private function makePngCardUpload(array $card, string $filename = 'card.png'): UploadedFile
    {
        $base = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
            true
        );
        // 移除 IEND（末尾 12 字节），插入与 SillyTavern 一致的 tEXt ccv3 块后再补回 IEND
        $ihdrEnd = strpos($base, 'IEND') - 4;
        $beforeEnd = substr($base, 0, $ihdrEnd);
        $iend = substr($base, $ihdrEnd);

        $text = 'ccv3'."\0".base64_encode(json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));

        return $this->fakeUpload($filename, $beforeEnd.$chunk.$iend, 'image/png');
    }

    private function rememberAvatarFromResponse(string $avatarUrl): void
    {
        if ($avatarUrl !== '') {
            $this->avatarFiles[] = basename(parse_url($avatarUrl, PHP_URL_PATH) ?: $avatarUrl);
        }
    }

    public function test_compact_gzip_upload_imports_character_book_and_jpeg_avatar(): void
    {
        $user = $this->makeActiveUser();
        Sanctum::actingAs($user);

        $card = $this->cardPayload();
        $compressed = gzencode(json_encode($card, JSON_UNESCAPED_UNICODE), 9);

        $response = $this->post('/api/v1/characters/import', [
            'content_compressed' => $this->fakeUpload('card.json.gz', $compressed, 'application/gzip'),
            'avatar' => $this->makeAvatarUpload(),
            'name' => $card['data']['name'],
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', $card['data']['name'])
            ->assertJsonPath('data.creator_id', $user->id);

        $characterId = $response->json('data.id');
        $avatarUrl = (string) $response->json('data.avatar_url');
        $this->rememberAvatarFromResponse($avatarUrl);

        $character = Character::query()->findOrFail($characterId);
        $book = WorldBook::query()->firstOrFail();

        $this->assertSame($book->id, (int) $character->default_world_book_id);
        $this->assertSame('chara_card_v3', $character->spec);
        $this->assertStringEndsWith('.jpg', $avatarUrl);
        $this->assertFileExists(storage_path('app/characters/'.basename($avatarUrl)));
        $this->assertSame(1, WorldBook::query()->count());
        $this->assertSame('测试内嵌世界书', $book->name);
        $this->assertSame(2, WorldBookEntry::query()->count());
        $this->assertDatabaseHas('character_world_book', [
            'character_id' => $character->id,
            'world_book_id' => $book->id,
        ]);
        $this->assertDatabaseHas('world_book_entries', [
            'world_book_id' => $book->id,
            'comment' => '',
            'content' => '第一条世界书内容',
        ]);

        $this->get(parse_url($avatarUrl, PHP_URL_PATH))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_compact_zlib_upload_without_avatar_still_imports(): void
    {
        $user = $this->makeActiveUser();
        Sanctum::actingAs($user);

        $card = $this->cardPayload();
        $compressed = gzcompress(json_encode($card, JSON_UNESCAPED_UNICODE), 9);

        $response = $this->post('/api/v1/characters/import', [
            'content_compressed' => $this->fakeUpload('card.json.zlib', $compressed, 'application/octet-stream'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', $card['data']['name']);

        $this->assertNull($response->json('data.avatar_url'));
        $this->assertSame(1, Character::query()->count());
        $this->assertSame(1, WorldBook::query()->count());
        $this->assertSame(2, WorldBookEntry::query()->count());
    }

    public function test_invalid_compressed_payload_returns_validation_error(): void
    {
        $user = $this->makeActiveUser();
        Sanctum::actingAs($user);

        $response = $this->post('/api/v1/characters/import', [
            'content_compressed' => $this->fakeUpload('card.json.gz', 'not-a-valid-gzip-payload', 'application/gzip'),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422)->assertJsonValidationErrors(['content_compressed']);
        $this->assertSame(0, Character::query()->count());
        $this->assertSame(0, WorldBook::query()->count());
    }

    public function test_legacy_png_upload_still_imports_and_keeps_original_png(): void
    {
        $user = $this->makeActiveUser();
        Sanctum::actingAs($user);

        $card = $this->cardPayload();
        $response = $this->post('/api/v1/characters/import', [
            'file' => $this->makePngCardUpload($card),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', $card['data']['name']);

        $avatarUrl = (string) $response->json('data.avatar_url');
        $this->rememberAvatarFromResponse($avatarUrl);

        $this->assertStringEndsWith('.png', $avatarUrl);
        $this->assertFileExists(storage_path('app/characters/'.basename($avatarUrl)));
        $this->assertSame(1, Character::query()->count());
        $this->assertSame(1, WorldBook::query()->count());
        $this->assertSame(2, WorldBookEntry::query()->count());
        $this->assertDatabaseHas('characters', ['id' => $response->json('data.id'), 'default_world_book_id' => WorldBook::query()->value('id')]);
    }

    public function test_uncompressed_json_content_import_still_works(): void
    {
        $user = $this->makeActiveUser();
        Sanctum::actingAs($user);

        $card = $this->cardPayload();
        $response = $this->postJson('/api/v1/characters/import', [
            'content' => json_encode($card, JSON_UNESCAPED_UNICODE),
        ]);
        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', $card['data']['name']);
        $this->assertSame(1, Character::query()->count());
        $this->assertSame(2, WorldBookEntry::query()->count());
    }

    private function makeActiveUser(): User
    {
        // SQLite 下枚举默认值可能不生效，显式写入 active，避免被 active 中间件判定为禁用。
        return User::factory()->create(['status' => 'active']);
    }
}
