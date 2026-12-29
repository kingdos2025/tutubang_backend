<?php

namespace Tests\Feature;

use App\Models\AiBillingRecord;
use App\Models\ChatMessage;
use App\Models\CreativeItem;
use App\Models\CreativeRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * 六维度验收补充用例：异常输入、并发/取消竞态、幂等、失败路径与限流。
 * 与 CreativeStudioTest 的 happy path 互补，交叉验证边界行为。
 */
class CreativeStudioHardeningTest extends CreativeStudioTest
{
    public function test_create_rejects_illegal_type_and_foreign_message(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $other = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $otherSession = \App\Models\ChatSession::create([
            'user_id' => $other->id,
            'character_id' => $character->id,
            'title' => '他人会话',
            'status' => 'active',
        ]);
        $otherMessage = ChatMessage::create([
            'session_id' => $otherSession->id,
            'user_id' => $other->id,
            'role' => 'assistant',
            'content' => '他人回复',
            'status' => 'completed',
        ]);
        Sanctum::actingAs($user);

        $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", ['type' => 'unknown'])
            ->assertUnprocessable();
        $this->postJson("/api/v1/chats/{$session->id}/messages/{$otherMessage->id}/creative-runs", ['type' => 'storyboard'])
            ->assertNotFound();
        $this->postJson("/api/v1/chats/{$otherSession->id}/messages/{$message->id}/creative-runs", ['type' => 'storyboard'])
            ->assertNotFound();

        // 空内容 / 越界参数
        $blank = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => '   ',
            'status' => 'completed',
        ]);
        $this->postJson("/api/v1/chats/{$session->id}/messages/{$blank->id}/creative-runs", ['type' => 'storyboard'])
            ->assertUnprocessable();
        $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'storyboard',
            'shot_count' => 99,
        ])->assertUnprocessable();
        $this->assertSame(0, CreativeRun::query()->count());
    }

    public function test_generate_only_queues_items_from_own_run(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/chat/completions')) {
                $payload = ['shots' => [
                    ['title' => '镜头一', 'prompt' => 'a quiet room, soft light', 'negative' => 'text'],
                    ['title' => '镜头二', 'prompt' => 'a bright window, morning light', 'negative' => 'text'],
                ]];

                return Http::response(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]], 200);
            }

            return Http::response([], 500);
        });

        $create = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", [
            'type' => 'storyboard', 'shot_count' => 2,
        ]);
        $create->assertStatus(202);
        $runId = $create->json('data.id');

        // 传入不属于本 run 的 item id，应报错而不是处理他人数据
        $foreign = CreativeItem::query()->create([
            'creative_run_id' => $runId,
            'type' => 'shot',
            'status' => 'completed',
        ]);
        $this->postJson("/api/v1/creative-runs/{$runId}/generate", ['item_ids' => [$foreign->id + 999]])
            ->assertUnprocessable();
    }

    public function test_upstream_failure_releases_billing_hold(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/chat/completions')) {
                $payload = ['shots' => [[
                    'title' => '会失败的镜头',
                    'prompt' => 'a rainy street at night',
                    'negative' => 'text',
                ]]];

                return Http::response(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]], 200);
            }
            if (str_ends_with($request->url(), '/image_generation')) {
                return Http::response(['base_resp' => ['status_code' => 1008, 'status_msg' => 'insufficient balance']], 402);
            }

            return Http::response([], 500);
        });

        $create = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", ['type' => 'storyboard', 'shot_count' => 1]);
        $runId = $create->json('data.id');
        $itemId = $create->json('data.items.0.id');

        $this->postJson("/api/v1/creative-runs/{$runId}/generate", ['item_ids' => [$itemId]])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'failed');

        $this->assertSame('failed', CreativeItem::findOrFail($itemId)->status);
        $this->assertSame(0, AiBillingRecord::query()->where('status', 'held')->count());
        $this->assertGreaterThan(0, AiBillingRecord::query()->whereIn('status', ['released', 'failed'])->count());
    }

    public function test_cancel_during_inflight_generation_does_not_mark_completed(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        $this->seedConnections($user, $character);
        Sanctum::actingAs($user);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/chat/completions')) {
                $payload = ['shots' => [[
                    'title' => '在途取消镜头',
                    'prompt' => 'a lonely lighthouse in the fog',
                    'negative' => 'text',
                ]]];

                return Http::response(['choices' => [['message' => ['content' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]]], 200);
            }
            if (str_ends_with($url, '/image_generation')) {
                // 模拟用户在上游生图调用期间取消任务
                $run = CreativeRun::query()->whereIn('status', ['planned', 'generating'])->latest('id')->first();
                if ($run) {
                    app(\App\Services\CreativeRunService::class)->cancel($run);
                }

                return Http::response(['data' => ['image_urls' => ['https://mock-cdn.test/cancelled.png']]], 200);
            }
            if ($url === 'https://mock-cdn.test/cancelled.png') {
                return Http::response(str_repeat('C', 600), 200, ['Content-Type' => 'image/png']);
            }

            return Http::response([], 500);
        });

        $create = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/creative-runs", ['type' => 'storyboard', 'shot_count' => 1]);
        $create->assertStatus(202);
        $runId = $create->json('data.id');
        $itemId = $create->json('data.items.0.id');

        $this->postJson("/api/v1/creative-runs/{$runId}/generate", ['item_ids' => [$itemId]])
            ->assertStatus(202);

        // 取消竞态下子项必须保持 cancelled，不能被覆盖为 completed，也不能留下悬空计费或文件
        $this->assertSame('cancelled', CreativeItem::findOrFail($itemId)->status);
        $this->assertNull(CreativeItem::findOrFail($itemId)->file);
        $this->assertSame('cancelled', CreativeRun::findOrFail($runId)->status);
        $this->assertSame(0, AiBillingRecord::query()->where('status', 'held')->count());
    }

    public function test_duplicate_store_plan_is_idempotent(): void
    {
        config()->set('queue.default', 'database');
        [$user, $character, $session, $message] = $this->makeWorld();
        $runs = app(\App\Services\CreativeRunService::class);
        $run = $runs->create($session, $message, 'storyboard', ['shot_count' => 1]);
        // 手动置为 planning，模拟队列两次投递
        $run->update(['status' => 'planning']);

        $items = [['type' => 'shot', 'position' => 0, 'title' => '镜头', 'prompt' => 'a quiet room', 'spec' => []]];
        $runs->storePlan($run, $items, 'minimax', 'mock-chat');
        $runs->storePlan($run, $items, 'minimax', 'mock-chat');

        $this->assertSame(1, CreativeItem::query()->where('creative_run_id', $run->id)->count());
        $this->assertSame(1, \App\Models\CreativeEvent::query()->where('creative_run_id', $run->id)->where('type', 'run.planned')->count());
    }

    public function test_sse_events_endpoint_is_rate_limited(): void
    {
        [$user, $character, $session, $message] = $this->makeWorld();
        Sanctum::actingAs($user);

        $run = CreativeRun::create([
            'user_id' => $user->id,
            'chat_session_id' => $session->id,
            'chat_message_id' => $message->id,
            'type' => 'storyboard',
            'status' => 'completed',
        ]);

        DB::table('cache')->delete();

        for ($i = 0; $i < 20; $i++) {
            $this->get('/api/v1/creative-runs/'.$run->id.'/events?after=999', ['Accept' => 'text/event-stream'])
                ->assertOk();
        }
        $this->get('/api/v1/creative-runs/'.$run->id.'/events?after=999', ['Accept' => 'text/event-stream'])
            ->assertStatus(429);
    }
}
