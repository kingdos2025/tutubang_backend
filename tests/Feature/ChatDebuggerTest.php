<?php

namespace Tests\Feature;

use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ChatMessage;
use App\Models\ChatModelCallLog;
use App\Models\ChatSession;
use App\Models\ModelPreset;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatDebuggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_records_the_exact_final_prompt_and_completion_summary(): void
    {
        [$user, $wallet, $connection, $preset, $session] = $this->chatFixture();

        Http::fake(fn () => Http::response(
                $this->sseBody('调试回复', 12, 7),
                200,
                ['Content-Type' => 'text/event-stream'],
            ));
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/chats/{$session->id}/messages", ['content' => '请记录我']);
        $response->assertOk();
        $streamed = $response->streamedContent();
        $this->assertStringContainsString('"type":"done"', $streamed);

        $this->assertSame(1, ChatModelCallLog::count());
        $log = ChatModelCallLog::firstOrFail();

        $this->assertSame('completed', $log->status);
        $this->assertSame('send', $log->call_type);
        $this->assertSame($session->id, (int) $log->chat_session_id);
        $this->assertSame('debug-model', $log->model);
        $this->assertSame('custom', $log->provider);
        $this->assertSame('调试预设', $log->preset_name);
        $this->assertSame('调试会话', $log->session_title);
        $this->assertSame($user->name, $log->user_name);
        $this->assertNotNull($log->assistant_message_id);
        $this->assertNotNull($log->finished_at);
        $this->assertSame(2, $log->message_count);
        $this->assertSame(19, $log->total_tokens);
        $this->assertSame('调试回复', $log->response_content);
        $this->assertSame('先想一下再回答', $log->response_reasoning);
        $this->assertSame(0.55, $log->request_payload['temperature']);
        $this->assertSame(512, $log->request_payload['max_tokens']);
        $this->assertTrue($log->request_payload['stream']);
        $this->assertSame(['include_usage' => true], $log->request_payload['stream_options']);
        $this->assertSame(
            [
                ['role' => 'system', 'content' => '系统：你是调试助手。'],
                ['role' => 'user', 'content' => '请记录我'],
            ],
            $log->request_payload['messages'],
        );
        $this->assertArrayNotHasKey('messages', $log->request_options);
        $this->assertSame(0.55, $log->request_options['temperature']);

        // 重新生成是第二次真实模型调用，必须追加记录，不能覆盖第一次。
        $response = $this->postJson("/api/v1/chats/{$session->id}/regenerate");
        $response->assertOk();
        $regenerateStream = $response->streamedContent();
        $this->assertStringContainsString('"type":"done"', $regenerateStream);

        $this->assertSame(2, ChatModelCallLog::count());
        $latest = ChatModelCallLog::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('regenerate', $latest->call_type);
        $this->assertSame('completed', $latest->status);
        $this->assertSame('调试回复', $latest->response_content);
        $this->assertSame('先想一下再回答', $latest->response_reasoning);
        $this->assertSame(
            [
                ['role' => 'system', 'content' => '系统：你是调试助手。'],
                ['role' => 'user', 'content' => '请记录我'],
            ],
            $latest->request_payload['messages'],
        );
    }

    public function test_failed_upstream_call_is_recorded_with_error(): void
    {
        [$user, , , , $session] = $this->chatFixture();

        Http::fake([
            'https://upstream.test/v1/chat/completions' => Http::response('upstream boom', 500),
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/chats/{$session->id}/messages", ['content' => '会失败的消息']);
        $response->assertOk();
        $response->streamedContent();

        $log = ChatModelCallLog::firstOrFail();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('上游接口返回 HTTP 500', (string) $log->error_message);
        $this->assertSame('会失败的消息', $log->request_payload['messages'][1]['content'] ?? null);
        $this->assertNull($log->response_content);
        $this->assertNull($log->response_reasoning);
        $this->assertNotNull($log->finished_at);
        $this->assertDatabaseHas('chat_messages', [
            'session_id' => $session->id,
            'role' => 'assistant',
            'status' => 'failed',
        ]);
    }

    public function test_only_super_admin_can_list_and_view_model_calls(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $log = $this->makeLog($user, [
            'session_title' => '权限验证会话',
            'model' => 'debug-model',
            'status' => 'completed',
        ]);

        $this->getJson('/api/v1/admin/debugger/model-calls')->assertUnauthorized();
        $this->getJson("/api/v1/admin/debugger/model-calls/{$log->id}")->assertUnauthorized();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/debugger/model-calls')->assertForbidden();
        $this->getJson("/api/v1/admin/debugger/model-calls/{$log->id}")->assertForbidden();

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/admin/debugger/model-calls')->assertForbidden();
        $this->getJson("/api/v1/admin/debugger/model-calls/{$log->id}")->assertForbidden();

        Sanctum::actingAs($superAdmin);
        $list = $this->getJson('/api/v1/admin/debugger/model-calls')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $log->id);
        $this->assertArrayNotHasKey('request', $list->json('data.items.0'));
        $this->assertArrayNotHasKey('request_payload', $list->json('data.items.0'));

        $this->getJson("/api/v1/admin/debugger/model-calls/{$log->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $log->id)
            ->assertJsonPath('data.request.messages.0.content', 'system final prompt')
            ->assertJsonPath('data.request.messages.1.content', 'user final prompt')
            ->assertJsonPath('data.response.content', 'complete model output')
            ->assertJsonPath('data.response.reasoning_content', 'complete reasoning trace');
    }

    public function test_list_supports_filters_search_and_force_delete_purges_logs(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $owner = User::factory()->create(['name' => '林小满', 'email' => 'lin@example.test', 'role' => 'user', 'status' => 'active']);
        $session = ChatSession::create([
            'user_id' => $owner->id,
            'title' => '筛选目标会话',
            'status' => 'active',
        ]);
        $matching = $this->makeLog($owner, [
            'chat_session_id' => $session->id,
            'session_title' => '筛选目标会话',
            'user_name' => '林小满',
            'user_email' => 'lin@example.test',
            'model' => 'debug-model',
            'status' => 'failed',
            'call_type' => 'regenerate',
        ]);
        $other = $this->makeLog($owner, [
            'session_title' => '另一个会话',
            'user_name' => '其他用户',
            'user_email' => 'other@example.test',
            'model' => 'other-model',
            'status' => 'completed',
        ]);

        Sanctum::actingAs($superAdmin);

        $this->getJson('/api/v1/admin/debugger/model-calls?status=failed')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $matching->id);

        $this->getJson('/api/v1/admin/debugger/model-calls?call_type=regenerate')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $matching->id);

        $this->getJson('/api/v1/admin/debugger/model-calls?search='.urlencode('林小满'))
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $matching->id);

        $this->getJson("/api/v1/admin/debugger/model-calls?session_id={$session->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $matching->id);

        $this->assertNotSame($matching->id, $other->id);
        $this->deleteJson("/api/v1/admin/chats/{$session->id}")->assertOk();
        $this->assertDatabaseMissing('chat_model_call_logs', ['id' => $matching->id]);
        $this->assertDatabaseHas('chat_model_call_logs', ['id' => $other->id]);
    }

    /** @return array{0: User, 1: WalletAccount, 2: ApiConnection, 3: ModelPreset, 4: ChatSession} */
    private function chatFixture(): array
    {
        $user = User::factory()->create([
            'name' => '调试用户',
            'email' => 'debug-user@example.test',
            'role' => 'user',
            'status' => 'active',
        ]);
        $wallet = WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 100000,
        ]);

        $provider = ApiProvider::create([
            'name' => '测试服务商',
            'driver' => 'custom',
            'base_url' => 'https://upstream.test/v1',
            'chat_base_url' => 'https://upstream.test/v1',
            'api_key_encrypted' => 'sk-test-debugger',
            'status' => 'active',
        ]);
        $connection = ApiConnection::create([
            'name' => '调试模型连接',
            'api_provider_id' => $provider->id,
            'model_type' => ApiConnection::TYPE_CHAT,
            'default_model' => 'debug-model',
            'status' => 'active',
            'priority' => 1,
            'billing_enabled' => true,
            'input_price' => 0.1,
            'output_price' => 0.2,
        ]);

        $preset = ModelPreset::create([
            'name' => '调试预设',
            'description' => '对话调试器测试',
            'parameters' => [
                'temperature' => 0.55,
                'openai_max_tokens' => 512,
                'top_p' => 0.9,
            ],
            'prompts' => [
                ['identifier' => 'main', 'role' => 'system', 'content' => '旧主提示词'],
                ['identifier' => 'chatHistory', 'role' => 'system', 'content' => ''],
            ],
            'prompt_order' => [
                [
                    'character_id' => 100000,
                    'order' => [
                        ['identifier' => 'main', 'enabled' => true],
                        ['identifier' => 'chatHistory', 'enabled' => true],
                    ],
                ],
            ],
            'system_prompt' => '系统：你是调试助手。',
            'is_public' => true,
        ]);

        $session = ChatSession::create([
            'user_id' => $user->id,
            'preset_id' => $preset->id,
            'api_connection_id' => $connection->id,
            'title' => '调试会话',
            'status' => 'active',
        ]);

        return [$user, $wallet, $connection, $preset, $session];
    }

    /** @param array<string, mixed> $overrides */
    private function makeLog(User $user, array $overrides = []): ChatModelCallLog
    {
        return ChatModelCallLog::create(array_merge([
            'user_id' => $user->id,
            'session_title' => '测试会话',
            'user_name' => $user->name,
            'user_email' => $user->email,
            'provider' => 'custom',
            'model' => 'debug-model',
            'call_type' => 'send',
            'status' => 'completed',
            'message_count' => 2,
            'prompt_chars' => 40,
            'request_payload' => [
                'model' => 'debug-model',
                'messages' => [
                    ['role' => 'system', 'content' => 'system final prompt'],
                    ['role' => 'user', 'content' => 'user final prompt'],
                ],
                'temperature' => 0.7,
                'max_tokens' => 256,
                'stream' => true,
            ],
            'request_options' => [
                'model' => 'debug-model',
                'temperature' => 0.7,
                'max_tokens' => 256,
                'stream' => true,
            ],
            'total_tokens' => 30,
            'output_chars' => 20,
            'reasoning_chars' => 24,
            'response_content' => 'complete model output',
            'response_reasoning' => 'complete reasoning trace',
            'finished_at' => now(),
        ], $overrides));
    }

    private function sseBody(string $content, int $inputTokens, int $outputTokens): string
    {
        $delta = json_encode([
            'model' => 'debug-model',
            'choices' => [
                [
                    'delta' => [
                        'reasoning_content' => '先想一下再回答',
                        'content' => $content,
                    ],
                    'finish_reason' => null,
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $done = json_encode([
            'model' => 'debug-model',
            'choices' => [
                ['delta' => [], 'finish_reason' => 'stop'],
            ],
            'usage' => [
                'prompt_tokens' => $inputTokens,
                'completion_tokens' => $outputTokens,
                'total_tokens' => $inputTokens + $outputTokens,
            ],
        ], JSON_UNESCAPED_UNICODE);

        return "data: {$delta}\n\ndata: {$done}\n\ndata: [DONE]\n\n";
    }
}
