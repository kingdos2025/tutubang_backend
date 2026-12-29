<?php

namespace Tests\Feature;

use App\Models\ApiConnection;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\ChatOutfitState;
use App\Models\ChatSession;
use App\Models\CreativeEvent;
use App\Models\CreativeItem;
use App\Models\CreativeRun;
use App\Models\Outfit;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CreativeStudioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('billing.point_step', 100);
        config()->set('billing.minimum_points', 100);
        config()->set('billing.overdraft_limit_points', 500);
    }

    public function test_outfit_library_and_chat_outfit_state_are_user_scoped(): void
    {
        [$user, $character, $session] = $this->makeWorld();
        $other = User::factory()->create(['role' => 'user', 'status' => 'active']);
        Sanctum::actingAs($user);

        $create = $this->postJson('/api/v1/outfits', [
            'name' => '月下白裙',
            'category' => '礼服',
            'tags' => 'white dress， straw hat,white dress',
            'owner_character_id' => $character->id,
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.name', '月下白裙')
            ->assertJsonPath('data.tags', 'white dress, straw hat, white dress');
        $outfitId = $create->json('data.id');

        $this->getJson('/api/v1/outfits')->assertOk()->assertJsonCount(1, 'data');
        $this->putJson('/api/v1/chats/'.$session->id.'/outfit', ['outfit_id' => $outfitId])
            ->assertOk()
            ->assertJsonPath('data.effective_tags', 'white dress, straw hat, white dress');
        $this->assertDatabaseHas('chat_outfit_states', [
            'chat_session_id' => $session->id,
            'outfit_id' => $outfitId,
        ]);
        $this->putJson('/api/v1/chats/'.$session->id.'/outfit', [
            'outfit_id' => null,
            'custom_tags' => 'red hoodie, jeans',
        ])->assertOk()->assertJsonPath('data.custom_tags', 'red hoodie, jeans');

        $this->putJson('/api/v1/outfits/'.$outfitId, ['name' => '月光白裙'])->assertOk();
        $this->assertSame('月光白裙', Outfit::findOrFail($outfitId)->name);

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/outfits')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson('/api/v1/outfits/'.$outfitId, ['name' => '越权修改'])->assertNotFound();
        $this->putJson('/api/v1/chats/'.$session->id.'/outfit', ['outfit_id' => $outfitId])->assertNotFound();

        Sanctum::actingAs($user);
        $this->deleteJson('/api/v1/outfits/'.$outfitId)->assertOk();
        $this->assertSoftDeleted('outfits', ['id' => $outfitId]);
    }

    public function test_storyboard_plan_and_image_generation_emit_ordered_events(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/chat/completions')) {
                $payload = [
                    'summary' => '少女在窗边回头',
                    'shots' => [
                        ['title' => '窗边回眸', 'caption' => '她回头看向你', 'prompt' => 'anime girl turning around by a rainy window, warm light', 'negative' => 'text, watermark', 'aspect_ratio' => '3:4'],
                        ['title' => '手部特写', 'caption' => '手指轻轻碰触窗沿', 'prompt' => 'close-up of fingers touching a wooden windowsill, rain outside', 'negative' => 'blurry', 'aspect_ratio' => '16:9'],
                    ],
                ];

                return Http::response([
                    'choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]],
                    'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 80],
                ], 200);
            }
            if (str_ends_with($url, '/image_generation')) {
                return Http::response(['data' => ['image_urls' => ['https://mock-cdn.test/generated.png']]], 200);
            }
            if ($url === 'https://mock-cdn.test/generated.png') {
                return Http::response(str_repeat('A', 600), 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(['message' => 'unexpected '.$url], 500);
        });

        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'storyboard',
            'shot_count' => 2,
            'style' => 'anime',
            'aspect_ratio' => '3:4',
            'image_model' => 'image-01',
        ]);
        $response->assertStatus(202)->assertJsonPath('data.status', 'planned');
        $runId = $response->json('data.id');
        $this->assertCount(2, $response->json('data.items'));
        $this->assertSame(['pending', 'pending'], CreativeItem::where('creative_run_id', $runId)->pluck('status')->all());
        $itemId = $response->json('data.items.0.id');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/completions'));

        $this->postJson("/api/v1/creative-runs/{$runId}/generate", ['item_ids' => [$itemId]])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'planned')
            ->assertJsonPath('data.completed_items', 1);

        $item = CreativeItem::findOrFail($itemId);
        $this->assertSame('completed', $item->status);
        $this->assertSame('image', $item->artifact_type);
        $this->assertNotNull($item->file);
        $oldFile = $item->file;
        $this->assertFileExists(storage_path('app/generations/images/'.$oldFile));

        // 修改提示词后旧图失效；再生成同一项会替换为新文件。
        $this->patchJson('/api/v1/creative-items/'.$itemId, [
            'title' => '修改后的镜头',
            'prompt' => 'a completely new camera angle, rain at night',
        ])->assertOk()->assertJsonPath('data.items.0.status', 'pending');
        $this->assertFileDoesNotExist(storage_path('app/generations/images/'.$oldFile));
        $this->postJson("/api/v1/creative-runs/{$runId}/generate", ['item_ids' => [$itemId]])
            ->assertStatus(202)
            ->assertJsonPath('data.completed_items', 1);
        $item->refresh();
        $this->assertSame('completed', $item->status);
        $this->assertSame('a completely new camera angle, rain at night', $item->prompt);
        $this->assertNotSame($oldFile, $item->file);
        $this->assertFileExists(storage_path('app/generations/images/'.$item->file));
        @unlink(storage_path('app/generations/images/'.$item->file));

        $events = CreativeEvent::where('creative_run_id', $runId)->orderBy('seq')->pluck('type')->all();
        $this->assertContains('run.planned', $events);
        $this->assertContains('item.completed', $events);
        $this->assertContains('run.updated', $events);
        $seqs = CreativeEvent::where('creative_run_id', $runId)->orderBy('seq')->pluck('seq')->map(fn ($v) => (int) $v)->all();
        $this->assertSame(range(1, count($seqs)), $seqs);

        // SSE 断线重连：after=2 只返回后续事件，不重放已经消费过的序号。
        $resume = $this->get('/api/v1/creative-runs/'.$runId.'/events?after=2', ['Accept' => 'text/event-stream']);
        $resume->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $resume->headers->get('content-type'));
        $body = $resume->streamedContent();
        $this->assertStringContainsString('run.planned', $body);
        $this->assertStringContainsString('item.completed', $body);
        $this->assertStringNotContainsString('"seq":2,', $body);

        $this->postJson("/api/v1/creative-runs/{$runId}/generate")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completed_items', 2);

        $other = User::factory()->create(['role' => 'user', 'status' => 'active']);
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/creative-runs/'.$runId)->assertNotFound();
        $this->postJson('/api/v1/creative-runs/'.$runId.'/generate')->assertNotFound();
    }

    public function test_manga_plan_returns_pages_panels_and_dialogue(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/chat/completions')) {
                $payload = ['title' => '雨夜重逢', 'pages' => [[
                    'title' => '第一页',
                    'panels' => [
                        ['title' => '雨中街道', 'prompt' => 'rainy street at night, cinematic comic panel', 'negative' => 'text, watermark', 'dialogue' => [['speaker' => '', 'text' => '那天的雨一直没有停。', 'kind' => 'narration']]],
                        ['title' => '回眸', 'prompt' => 'young woman looking back under an umbrella, ink line art', 'negative' => 'blurry', 'dialogue' => [['speaker' => '她', 'text' => '你终于来了。', 'kind' => 'speech']]],
                    ],
                ]]];

                return Http::response(['choices' => [['message' => ['content' => '```json\\n'.json_encode($payload, JSON_UNESCAPED_UNICODE).'\\n```']]]], 200);
            }

            return Http::response([], 200);
        });

        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'manga',
            'page_count' => 1,
            'panels_per_page' => 2,
            'style' => 'manga',
        ]);
        $response->assertStatus(202)->assertJsonPath('data.status', 'planned');
        $items = $response->json('data.items');
        $this->assertCount(2, $items);
        $this->assertSame('panel', $items[0]['type']);
        $this->assertSame(0, $items[0]['page_index']);
        $this->assertSame('narration', $items[0]['spec']['dialogue'][0]['kind']);
        $this->assertSame('speech', $items[1]['spec']['dialogue'][0]['kind']);
    }

    public function test_voice_binding_and_voice_generation_use_character_voice(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/characters/'.$character->id.'/voice')->assertOk();
        $this->putJson('/api/v1/characters/'.$character->id.'/voice', [
            'voice_id' => 'male-qn-qingse',
            'narrator_voice_id' => 'female-shaonv',
        ])->assertOk()->assertJsonPath('data.voice_id', 'male-qn-qingse');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/chat/completions')) {
                $payload = ['language' => 'zh', 'segments' => [
                    ['speaker' => '林晚', 'script' => '你来了。', 'tone' => '柔和'],
                    ['speaker' => '', 'script' => '窗外的雨还在下。', 'tone' => '平静'],
                ]];

                return Http::response(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]], 200);
            }
            if (str_ends_with($url, '/t2a_v2')) {
                return Http::response([
                    'base_resp' => ['status_code' => 0, 'status_msg' => 'ok'],
                    'data' => ['audio' => str_repeat('fffb90', 100)],
                    'extra_info' => ['audio_length' => 1200],
                ], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'voice',
            'language' => 'zh',
            'max_clips' => 2,
            'tts_model' => 'speech-2.8-hd',
        ]);
        $response->assertStatus(202)->assertJsonPath('data.status', 'planned');
        $runId = $response->json('data.id');
        $this->postJson("/api/v1/creative-runs/{$runId}/generate")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.completed_items', 2);

        $items = CreativeItem::where('creative_run_id', $runId)->orderBy('position')->get();
        $this->assertSame('male-qn-qingse', $items[0]->spec['voice_id']);
        $this->assertSame('female-shaonv', $items[1]->spec['voice_id']);
        foreach ($items as $item) {
            $this->assertSame('audio', $item->artifact_type);
            $this->assertFileExists(storage_path('app/generations/voices/'.$item->file));
            @unlink(storage_path('app/generations/voices/'.$item->file));
        }
    }

    public function test_cancelled_run_cannot_be_generated_again(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/chat/completions')) {
                $payload = ['shots' => [[
                    'title' => '将被取消的镜头',
                    'prompt' => 'a quiet library at dusk, warm lamp light',
                    'negative' => 'text, watermark',
                ]]];

                return Http::response(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]], 200);
            }

            return Http::response([], 500);
        });

        $create = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'storyboard',
            'shot_count' => 1,
        ]);
        $create->assertStatus(202)->assertJsonPath('data.status', 'planned');
        $runId = $create->json('data.id');
        $this->postJson("/api/v1/creative-runs/{$runId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.items.0.status', 'cancelled');
        $this->postJson("/api/v1/creative-runs/{$runId}/generate")->assertUnprocessable();
        $this->assertSame('cancelled', CreativeRun::findOrFail($runId)->status);
    }

    public function test_database_queue_processes_plan_and_generation_jobs(): void
    {
        config()->set('queue.default', 'database');
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/chat/completions')) {
                $payload = ['shots' => [[
                    'title' => '队列镜头',
                    'caption' => '异步任务生成',
                    'prompt' => 'quiet rainy night street, single girl under umbrella',
                    'negative' => 'text, watermark',
                    'aspect_ratio' => '1:1',
                ]]];

                return Http::response(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]], 200);
            }
            if (str_ends_with($url, '/image_generation')) {
                return Http::response(['data' => ['image_urls' => ['https://mock-cdn.test/queued.png']]], 200);
            }
            if ($url === 'https://mock-cdn.test/queued.png') {
                return Http::response(str_repeat('B', 600), 200, ['Content-Type' => 'image/png']);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });

        $create = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'storyboard',
            'shot_count' => 1,
        ]);
        $create->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $runId = $create->json('data.id');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('jobs')->where('payload', 'like', '%PlanCreativeRun%')->count());

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();
        $run = CreativeRun::with('items')->findOrFail($runId);
        $this->assertSame('planned', $run->status);
        $this->assertCount(1, $run->items);
        $item = $run->items->first();

        $this->postJson("/api/v1/creative-runs/{$runId}/generate", ['item_ids' => [$item->id]])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'generating');
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('jobs')->where('payload', 'like', '%GenerateCreativeItem%')->count());

        // 计费成功还会广播 WalletChanged，所以把测试队列里的事件和生成 Job 一起消费完。
        for ($i = 0; $i < 8 && \Illuminate\Support\Facades\DB::table('jobs')->count() > 0; $i++) {
            $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();
        }
        $run->refresh();
        $item->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame('completed', $item->status);
        $this->assertFileExists(storage_path('app/generations/images/'.$item->file));
        @unlink(storage_path('app/generations/images/'.$item->file));
    }

    /**
     * @return array{0:User,1:Character,2:ChatSession,3:ChatMessage}
     */
    protected function makeWorld(): array
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $character = Character::create([
            'creator_id' => $user->id,
            'name' => '林晚',
            'description' => '黑色长发，琥珀色眼睛，喜欢在雨天看书。',
            'image_appearance' => 'black long hair, amber eyes, slim build',
            'visibility' => 'public',
            'status' => 'published',
            'spec' => 'chara_card_v3',
            'spec_version' => '3.0',
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'character_id' => $character->id,
            'title' => '雨夜对话',
            'status' => 'active',
        ]);
        $message = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => '雨点落在窗沿，林晚回头看向你：“你来了。窗外的雨还在下。”',
            'status' => 'completed',
        ]);
        ChatOutfitState::create([
            'user_id' => $user->id,
            'chat_session_id' => $session->id,
            'custom_tags' => '白衬衫, 深蓝色长裙',
        ]);

        return [$user, $character, $session, $message];
    }

    protected function seedConnections(User $user, Character $character): void
    {
        WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 100000,
        ]);
        ApiConnection::create([
            'name' => '测试对话',
            'provider' => 'minimax',
            'base_url' => 'https://mock-ai.test/v1',
            'default_model' => 'mock-chat',
            'api_key_encrypted' => 'test-key',
            'model_type' => 'chat',
            'status' => 'active',
            'input_price' => 0.5,
            'output_price' => 1.5,
            'billing_enabled' => true,
        ]);
        ApiConnection::create([
            'name' => '测试生图',
            'provider' => 'minimax',
            'base_url' => 'https://mock-media.test',
            'default_model' => 'image-01',
            'api_key_encrypted' => 'test-key',
            'model_type' => 'image',
            'status' => 'active',
            'unit_price' => 0.02,
            'billing_enabled' => true,
        ]);
        ApiConnection::create([
            'name' => '测试配音',
            'provider' => 'minimax',
            'base_url' => 'https://mock-media.test',
            'default_model' => 'speech-2.8-hd',
            'api_key_encrypted' => 'test-key',
            'model_type' => 'tts',
            'status' => 'active',
            'unit_price' => 0.01,
            'unit_seconds' => 1,
            'billing_enabled' => true,
        ]);
    }
}
