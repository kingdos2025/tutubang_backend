<?php

namespace Tests\Feature;

use App\Models\AiBillingRecord;
use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ImagePromptCompileTest extends TestCase
{
    use RefreshDatabase;

    public function test_fenced_json_with_explanation_and_trailing_comma_is_accepted(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::response($this->compileResponse(
                "下面是编译好的提示词：\n```json\n{\n  \"prompt\": \"anime girl, silver hair, rainy window, cinematic light\",\n  \"negative\": \"lowres, extra fingers\",\n  \"summary\": \"雨夜窗边的银发少女\",\n}\n```\n希望符合你的要求。"
            )),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.prompt', 'anime girl, silver hair, rainy window, cinematic light')
            ->assertJsonPath('data.negative', 'lowres, extra fingers')
            ->assertJsonPath('data.summary', '雨夜窗边的银发少女');
        Http::assertSentCount(1);
        $this->assertSame('settled', AiBillingRecord::query()->firstOrFail()->status);
        $this->assertSame(1, AiBillingRecord::query()->count());
    }

    public function test_invalid_json_output_is_retried_once_without_creating_two_charges(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::sequence()
                ->push($this->compileResponse('抱歉，我忘记按要求输出 JSON 了。'))
                ->push($this->compileResponse(json_encode([
                    'prompt' => 'anime girl, silver hair, standing by a rainy window',
                    'negative' => 'lowres, extra fingers',
                    'summary' => '雨夜窗边的银发少女',
                ], JSON_UNESCAPED_UNICODE))),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.prompt', 'anime girl, silver hair, standing by a rainy window');
        Http::assertSentCount(2);
        $sent = Http::recorded();
        $retryMessages = $sent[1][0]->data()['messages'] ?? [];
        $this->assertStringContainsString('上一次回复无法解析为合法 JSON', (string) (end($retryMessages)['content'] ?? ''));
        $this->assertSame(1, AiBillingRecord::query()->count());
        $this->assertSame('settled', AiBillingRecord::query()->firstOrFail()->status);
    }

    public function test_two_invalid_json_replies_fail_free_instead_of_charging(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::sequence()
                ->push($this->compileResponse('不是 JSON 的回复'))
                ->push($this->compileResponse('仍然不是 JSON 的回复')),
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ])->assertStatus(502)->assertJsonPath('message', '生图提示词编译失败：提示词编译结果不是有效 JSON，请重试');

        Http::assertSentCount(2);
        $record = AiBillingRecord::query()->firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertSame(0, (int) $record->charged_diamonds);
        $wallet = WalletAccount::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(100000, (int) $wallet->diamonds);
    }

    /** @return array{0: User, 1: ChatSession, 2: ChatMessage} */
    protected function makeCompileFixture(): array
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 100000,
        ]);
        $provider = ApiProvider::create([
            'name' => 'RBQ 编译测试',
            'driver' => 'rbq',
            'base_url' => 'https://gnai.rbq.my',
            'api_key_encrypted' => 'rbq-key',
            'status' => 'active',
        ]);
        $connection = ApiConnection::create([
            'name' => 'RBQ Chat - gemini-4-hydrogen',
            'api_provider_id' => $provider->id,
            'model_type' => 'chat',
            'default_model' => 'gemini-4-hydrogen',
            'input_price' => 3,
            'output_price' => 6,
            'cache_read_price' => 1,
            'cache_write_price' => 2,
            'billing_enabled' => true,
            'status' => 'active',
            'priority' => 200,
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'api_connection_id' => $connection->id,
            'title' => '提示词编译测试',
            'status' => 'active',
        ]);
        $message = ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => '雨点落在窗沿，她回头看向你。',
            'status' => 'completed',
        ]);

        return [$user, $session, $message];
    }

    protected function compileResponse(string $content): array
    {
        return [
            'choices' => [
                ['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop'],
            ],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50, 'total_tokens' => 150],
        ];
    }
}
