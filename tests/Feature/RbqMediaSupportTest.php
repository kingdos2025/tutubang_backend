<?php

namespace Tests\Feature;

use App\Exceptions\BillingException;
use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\CreativeItem;
use App\Models\CreativeRun;
use App\Models\ImageGeneration;
use App\Models\MessageCreation;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\BillingService;
use App\Services\CreativeItemGenerationService;
use App\Services\MessageCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class RbqMediaSupportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('billing.point_step', 100);
        config()->set('billing.minimum_points', 100);
        config()->set('billing.overdraft_limit_points', 500);
        config()->set('services.minimax.api_key', '');
    }

    public function test_media_options_list_every_enabled_provider_and_its_own_voices(): void
    {
        $user = $this->makeUser();
        [$minimax, $rbq] = $this->seedProviders();
        $minimaxImage = $this->makeConnection($minimax, 'image', 'image-01', 1);
        $minimaxTts = $this->makeConnection($minimax, 'tts', 'speech-2.8-hd', 1);
        $rbqImage = $this->makeConnection($rbq, 'image', 'nai-diffusion-5-full', 100);
        $rbqTts = $this->makeConnection($rbq, 'tts', 'tts-1', 100);

        Http::fake([
            'https://gnai.rbq.my/v1/audio/voices' => Http::response([
                'voices' => [
                    ['id' => 'ruby', 'name' => 'Ruby', 'gender' => 'female', 'source' => 'preset'],
                    ['id' => 'default', 'name' => 'Default'],
                ],
                'default_voice' => 'ruby',
            ]),
        ]);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/media/options')->assertOk();

        $this->assertContains('image-01', $response->json('data.image_models'));
        $this->assertContains('nai-diffusion-5-full', $response->json('data.image_models'));
        $this->assertContains('speech-2.8-hd', $response->json('data.tts_models'));
        $this->assertContains('tts-1', $response->json('data.tts_models'));
        $this->assertTrue($response->json('data.image_configured'));
        $this->assertTrue($response->json('data.tts_configured'));

        $voicesByModel = $response->json('data.voices_by_model');
        $this->assertSame('ruby', $voicesByModel['tts-1'][0]['id']);
        $this->assertSame('female-shaonv', $voicesByModel['speech-2.8-hd'][0]['id']);
        $this->assertNotSame(
            $voicesByModel['tts-1'],
            $voicesByModel['speech-2.8-hd'],
        );

        // 选中 RBQ 的模型时，即使 MiniMax 连接的 priority 更小，也必须使用 RBQ 连接。
        $service = app(MessageCreationService::class);
        [$imageConnection, $imageModel] = $service->resolveMediaTarget(ApiConnection::TYPE_IMAGE, 'nai-diffusion-5-full', null);
        $this->assertSame($rbqImage->id, $imageConnection->id);
        $this->assertSame('nai-diffusion-5-full', $imageModel);

        [$ttsConnection, $ttsModel] = $service->resolveMediaTarget(ApiConnection::TYPE_TTS, 'tts-1', null);
        $this->assertSame($rbqTts->id, $ttsConnection->id);
        $this->assertSame('tts-1', $ttsModel);

        // 不传模型时仍按原有优先级选 MiniMax 连接。
        [$defaultConnection, $defaultModel] = $service->resolveMediaTarget(ApiConnection::TYPE_IMAGE, null, null);
        $this->assertSame($minimaxImage->id, $defaultConnection->id);
        $this->assertSame('image-01', $defaultModel);
    }

    public function test_rbq_image_generation_uses_novelai_protocol_and_saves_zip_png(): void
    {
        $user = $this->makeUser();
        [$minimax, $rbq] = $this->seedProviders();
        $this->makeConnection($minimax, 'image', 'image-01', 1);
        $this->makeConnection($rbq, 'image', 'nai-diffusion-5-full', 100);

        $png = "\x89PNG\r\n\x1a\n".str_repeat('A', 600);
        $zipBytes = $this->makeZip(['output.png' => $png]);

        Http::fake([
            'https://gnai.rbq.my/ai/generate-image' => Http::response($zipBytes, 200, ['Content-Type' => 'application/zip']),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/v1/images/generate', [
            'prompt' => "1girl, silver hair, rain, masterpiece\nAvoid: lowres, bad anatomy",
            'model' => 'nai-diffusion-5-full',
            'aspect_ratio' => '16:9',
            'n' => 1,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.model', 'nai-diffusion-5-full');
        $this->assertCount(1, $response->json('data.files'));

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://gnai.rbq.my/ai/generate-image') {
                return false;
            }
            $body = $request->data();
            $params = $body['parameters'] ?? [];

            return $request->hasHeader('Authorization', 'Bearer rbq-key')
                && ($body['action'] ?? null) === 'generate'
                && ($body['model'] ?? null) === 'nai-diffusion-5-full'
                && ($body['input'] ?? null) === '1girl, silver hair, rain, masterpiece'
                && ($params['negative_prompt'] ?? null) === 'lowres, bad anatomy'
                && (int) ($params['width'] ?? 0) === 1344
                && (int) ($params['height'] ?? 0) === 768
                && (int) ($params['n_samples'] ?? 0) === 1
                && (int) ($params['params_version'] ?? 0) === 4;
        });

        $file = $response->json('data.files.0');
        $this->assertFileExists(storage_path('app/generations/images/'.$file));
        @unlink(storage_path('app/generations/images/'.$file));

        $record = ImageGeneration::query()->firstOrFail();
        $this->assertSame('completed', $record->status);
    }

    public function test_rbq_voice_generation_uses_openai_tts_protocol_and_voice_catalog(): void
    {
        $user = $this->makeUser();
        [$minimax, $rbq] = $this->seedProviders();
        $this->makeConnection($minimax, 'tts', 'speech-2.8-hd', 1);
        $this->makeConnection($rbq, 'tts', 'tts-1', 100);

        $audio = 'ID3'.str_repeat('B', 600);
        Http::fake([
            'https://gnai.rbq.my/v1/audio/voices' => Http::response([
                'voices' => [['id' => 'ruby', 'name' => 'Ruby']],
                'default_voice' => 'ruby',
            ]),
            'https://gnai.rbq.my/v1/audio/speech' => Http::response($audio, 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/v1/voices/generate', [
            'text' => '测试一下语音',
            'model' => 'tts-1',
            'voice_id' => 'ruby',
            'format' => 'mp3',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.model', 'tts-1')
            ->assertJsonPath('data.voice_id', 'ruby')
            ->assertJsonPath('data.voice_name', 'Ruby');

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://gnai.rbq.my/v1/audio/speech') {
                return false;
            }
            $body = $request->data();

            return $request->hasHeader('Authorization', 'Bearer rbq-key')
                && ($body['model'] ?? null) === 'tts-1'
                && ($body['input'] ?? null) === '测试一下语音'
                && ($body['voice'] ?? null) === 'ruby'
                && ($body['response_format'] ?? null) === 'mp3';
        });

        $file = $response->json('data.file');
        $this->assertFileExists(storage_path('app/generations/voices/'.$file));
        @unlink(storage_path('app/generations/voices/'.$file));
    }

    public function test_rbq_voice_maps_stale_minimax_voice_to_rbq_default(): void
    {
        $user = $this->makeUser();
        [$minimax, $rbq] = $this->seedProviders();
        $this->makeConnection($minimax, 'tts', 'speech-2.8-hd', 1);
        $this->makeConnection($rbq, 'tts', 'tts-1', 100);

        Http::fake([
            'https://gnai.rbq.my/v1/audio/voices' => Http::response(['voices' => [['id' => 'ruby', 'name' => 'Ruby']], 'default_voice' => 'ruby']),
            'https://gnai.rbq.my/v1/audio/speech' => Http::response('ID3'.str_repeat('C', 600), 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson('/api/v1/voices/generate', [
            'text' => '旧前端仍传 MiniMax 音色',
            'model' => 'tts-1',
            'voice_id' => 'female-shaonv',
            'format' => 'mp3',
        ]);

        $response->assertCreated()->assertJsonPath('data.voice_id', 'default');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://gnai.rbq.my/v1/audio/speech'
            && ($request->data()['voice'] ?? null) === 'default');

        $file = $response->json('data.file');
        @unlink(storage_path('app/generations/voices/'.$file));
    }

    public function test_voice_price_is_inactive_until_billing_switch_is_on(): void
    {
        [$minimax, $rbq] = $this->seedProviders();
        $connection = $this->makeConnection($rbq, 'tts', 'tts-1', 100);
        $billing = app(BillingService::class);

        // Filling unit_price while leaving 启用按量计费 off is the exact production misconfiguration.
        $connection->update(['billing_enabled' => false]);
        try {
            $billing->priceFor('tts-1', 'tts');
            $this->fail('Expected disabled billing to block the call.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('启用按量计费', $e->getMessage());
            $this->assertStringContainsString('TTS模型管理', $e->getMessage());
        }

        $connection->update(['billing_enabled' => true]);
        $price = $billing->priceFor('tts-1', 'tts');
        $this->assertTrue((bool) $price->is_active);
        $this->assertEqualsWithDelta(0.01, (float) $price->unit_price, 0.000001);
    }

    public function test_message_level_image_and_voice_use_the_selected_rbq_connections(): void
    {
        $user = $this->makeUser();
        [$minimax, $rbq] = $this->seedProviders();
        $this->makeConnection($minimax, 'image', 'image-01', 1);
        $this->makeConnection($minimax, 'tts', 'speech-2.8-hd', 1);
        $this->makeConnection($rbq, 'image', 'nai-diffusion-5-full', 100);
        $this->makeConnection($rbq, 'tts', 'tts-1', 100);

        $character = Character::create([
            'creator_id' => $user->id,
            'name' => '测试角色',
            'description' => '雨夜里的角色',
            'visibility' => 'public',
            'status' => 'published',
            'spec' => 'chara_card_v3',
            'spec_version' => '3.0',
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'character_id' => $character->id,
            'title' => 'RBQ 消息级创作',
            'status' => 'active',
        ]);
        $message = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => '雨点落在窗沿，她回头看向你。',
            'status' => 'completed',
        ]);

        $zipBytes = $this->makeZip(['output.png' => "\x89PNG\r\n\x1a\n".str_repeat('D', 600)]);
        Http::fake([
            'https://gnai.rbq.my/ai/generate-image' => Http::response($zipBytes, 200, ['Content-Type' => 'application/zip']),
            'https://gnai.rbq.my/v1/audio/voices' => Http::response(['voices' => [['id' => 'ruby', 'name' => 'Ruby']]]),
            'https://gnai.rbq.my/v1/audio/speech' => Http::response('ID3'.str_repeat('E', 600), 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        Sanctum::actingAs($user);

        $imageResponse = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image", [
            'prompt' => 'anime girl by a rainy window',
            'negative_prompt' => 'lowres',
            'prompt_compiled' => true,
            'model' => 'nai-diffusion-5-full',
            'aspect_ratio' => '3:4',
        ]);
        $imageResponse->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.model', 'nai-diffusion-5-full');
        $this->assertNotNull(MessageCreation::query()->where('type', 'image')->firstOrFail()->result['files'][0] ?? null);

        $voiceResponse = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/voice", [
            'text' => '消息级 RBQ 语音',
            'voice_id' => 'ruby',
            'model' => 'tts-1',
            'format' => 'mp3',
        ]);
        $voiceResponse->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.model', 'tts-1');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://gnai.rbq.my/ai/generate-image'
            && ($request->data()['model'] ?? null) === 'nai-diffusion-5-full');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://gnai.rbq.my/v1/audio/speech'
            && ($request->data()['model'] ?? null) === 'tts-1');

        foreach (MessageCreation::query()->get() as $creation) {
            $result = $creation->result ?: [];
            foreach ([$result['files'] ?? [], [$result['file'] ?? null]] as $files) {
                foreach ((array) $files as $file) {
                    if (! is_string($file) || $file === '') {
                        continue;
                    }
                    $dir = $creation->type === 'image' ? 'images' : 'voices';
                    @unlink(storage_path('app/generations/'.$dir.'/'.$file));
                }
            }
        }
    }

    public function test_creative_storyboard_image_uses_selected_rbq_model_not_minimax_fallback(): void
    {
        $user = $this->makeUser();
        [$minimax, $rbq] = $this->seedProviders();
        $this->makeConnection($minimax, 'image', 'image-01', 1);
        $this->makeConnection($rbq, 'image', 'nai-diffusion-4-5-full', 230);

        $character = Character::create([
            'creator_id' => $user->id,
            'name' => '测试角色',
            'visibility' => 'public',
            'status' => 'published',
            'spec' => 'chara_card_v3',
            'spec_version' => '3.0',
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'character_id' => $character->id,
            'title' => 'RBQ 分镜',
            'status' => 'active',
        ]);
        $run = CreativeRun::create([
            'user_id' => $user->id,
            'chat_session_id' => $session->id,
            'type' => 'storyboard',
            'status' => 'generating',
            'params' => ['image_model' => 'nai-diffusion-4-5-full'],
            'total_items' => 1,
        ]);
        $item = CreativeItem::create([
            'creative_run_id' => $run->id,
            'type' => 'shot',
            'position' => 1,
            'title' => '雨夜镜头',
            'status' => 'queued',
            'prompt' => 'anime girl by a rainy window',
            'negative' => 'lowres',
            'aspect_ratio' => '3:4',
        ]);

        $zipBytes = $this->makeZip(['output.png' => "\x89PNG\r\n\x1a\n".str_repeat('F', 600)]);
        Http::fake([
            'https://gnai.rbq.my/ai/generate-image' => Http::response($zipBytes, 200, ['Content-Type' => 'application/zip']),
        ]);

        app(CreativeItemGenerationService::class)->generate($item->id);

        $item->refresh();
        $this->assertSame('completed', $item->status);
        $this->assertSame('image', $item->artifact_type);
        $this->assertNotNull($item->file);
        $this->assertFileExists(storage_path('app/generations/images/'.$item->file));
        @unlink(storage_path('app/generations/images/'.$item->file));

        Http::assertSent(fn ($request): bool => $request->url() === 'https://gnai.rbq.my/ai/generate-image'
            && ($request->data()['model'] ?? null) === 'nai-diffusion-4-5-full');
    }

    protected function makeUser(): User
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 100000,
        ]);

        return $user;
    }

    /** @return array{0: ApiProvider, 1: ApiProvider} */
    protected function seedProviders(): array
    {
        $minimax = ApiProvider::create([
            'name' => 'MiniMax 测试服务商',
            'driver' => 'minimax',
            'base_url' => 'https://api.minimax.test',
            'api_key_encrypted' => 'minimax-key',
            'status' => 'active',
        ]);
        $rbq = ApiProvider::create([
            'name' => 'RBQ 测试服务商',
            'driver' => 'rbq',
            'base_url' => 'https://gnai.rbq.my',
            'api_key_encrypted' => 'rbq-key',
            'status' => 'active',
        ]);

        return [$minimax, $rbq];
    }

    protected function makeConnection(ApiProvider $provider, string $type, string $model, int $priority): ApiConnection
    {
        return ApiConnection::create([
            'name' => $provider->name.' / '.$model,
            'api_provider_id' => $provider->id,
            'model_type' => $type,
            'default_model' => $model,
            'status' => 'active',
            'priority' => $priority,
            'unit_price' => $type === 'image' ? 0.02 : 0.01,
            'unit_seconds' => 10,
            'billing_enabled' => true,
        ]);
    }

    /**
     * @param  array<string, string>  $entries
     */
    protected function makeZip(array $entries): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rbq-test-');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
