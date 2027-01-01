<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\ChatController;
use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ChatSession;
use App\Models\ModelPreset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class ChatOutputTokenSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create(['role' => 'user', 'status' => 'active']);
    }

    private function makeChatConnection(string $model = 'test-chat-model'): ApiConnection
    {
        $provider = ApiProvider::create([
            'name' => '测试对话服务商',
            'driver' => 'openai',
            'base_url' => 'https://chat.example.test',
            'api_key_encrypted' => 'test-key',
            'status' => 'active',
        ]);

        return ApiConnection::create([
            'name' => '测试对话模型',
            'api_provider_id' => $provider->id,
            'model_type' => ApiConnection::TYPE_CHAT,
            'default_model' => $model,
            'status' => 'active',
            'priority' => 1,
            'billing_enabled' => true,
        ]);
    }

    public function test_chat_settings_persist_max_output_tokens_and_enforce_range(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'title' => '测试会话',
            'status' => 'active',
        ]);

        $this->patchJson("/api/v1/chats/{$session->id}", ['max_output_tokens' => 655355])
            ->assertOk()
            ->assertJsonPath('data.context.max_output_tokens', 655355);
        $this->assertSame(655355, (int) $session->fresh()->context['max_output_tokens']);

        $this->patchJson("/api/v1/chats/{$session->id}", ['max_output_tokens' => 1024])
            ->assertOk()
            ->assertJsonPath('data.context.max_output_tokens', 1024);

        $this->patchJson("/api/v1/chats/{$session->id}", ['max_output_tokens' => 1023])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['max_output_tokens']);
        $this->patchJson("/api/v1/chats/{$session->id}", ['max_output_tokens' => 655356])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['max_output_tokens']);

        $this->patchJson("/api/v1/chats/{$session->id}", ['max_output_tokens' => null])->assertOk();
        $this->assertArrayNotHasKey('max_output_tokens', $session->fresh()->context ?? []);
    }

    public function test_chat_options_expose_output_token_limits_default_and_preset_value(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $connection = $this->makeChatConnection();
        $preset = ModelPreset::create([
            'tenant_id' => null,
            'api_connection_id' => $connection->id,
            'name' => '带最大输出的公开预设',
            'parameters' => ['openai_max_tokens' => 65535],
            'is_default' => false,
            'is_public' => true,
            'created_by' => $user->id,
        ]);

        $response = $this->getJson('/api/v1/chat/options')->assertOk();
        $response->assertJsonPath('data.limits.max_output_tokens.min', 1024);
        $response->assertJsonPath('data.limits.max_output_tokens.max', 655355);
        $response->assertJsonPath('data.defaults.max_output_tokens', 4096);

        $row = collect($response->json('data.presets'))->firstWhere('id', $preset->id);
        $this->assertIsArray($row);
        $this->assertSame(65535, $row['max_output_tokens']);
    }

    public function test_generation_options_resolve_max_output_tokens_by_precedence_and_clamp(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $connection = $this->makeChatConnection();
        $preset = ModelPreset::create([
            'tenant_id' => null,
            'api_connection_id' => $connection->id,
            'name' => '人工推理预设',
            'parameters' => ['openai_max_tokens' => 65535],
            'is_default' => false,
            'is_public' => true,
            'created_by' => $user->id,
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'preset_id' => $preset->id,
            'title' => '测试会话',
            'status' => 'active',
            'context' => ['model' => $connection->default_model],
        ]);

        $controller = app(ChatController::class);
        $method = new ReflectionMethod($controller, 'generationOptions');
        $method->setAccessible(true);

        // 仅预设：使用预设的 65535
        $options = $method->invoke($controller, $session, [], $connection);
        $this->assertSame(65535, $options['max_output_tokens']);

        // 会话 context 覆盖预设
        $session->context = ['model' => $connection->default_model, 'max_output_tokens' => 20000];
        $options = $method->invoke($controller, $session, [], $connection);
        $this->assertSame(20000, $options['max_output_tokens']);

        // 单次请求覆盖会话 context
        $options = $method->invoke($controller, $session, ['max_output_tokens' => 30000], $connection);
        $this->assertSame(30000, $options['max_output_tokens']);

        // 超上限夹到 655355
        $session->context = ['model' => $connection->default_model, 'max_output_tokens' => 999999];
        $options = $method->invoke($controller, $session, [], $connection);
        $this->assertSame(655355, $options['max_output_tokens']);

        // 低于用户设置下限时夹到 1024
        $session->context = ['model' => $connection->default_model, 'max_output_tokens' => 512];
        $options = $method->invoke($controller, $session, [], $connection);
        $this->assertSame(1024, $options['max_output_tokens']);

        // 预设超过硬上限时也夹到 655355
        $preset->update(['parameters' => ['openai_max_tokens' => 700000]]);
        $session->preset_id = $preset->id;
        $session->context = ['model' => $connection->default_model];
        $options = $method->invoke($controller, $session->fresh(), [], $connection);
        $this->assertSame(655355, $options['max_output_tokens']);

        // 无预设、无设置时使用默认值 4096
        $preset->update(['is_public' => false, 'created_by' => null]);
        $session->forceFill([
            'preset_id' => null,
            'context' => ['model' => $connection->default_model],
        ])->save();
        $options = $method->invoke($controller, $session->fresh(), [], $connection);
        $this->assertSame(4096, $options['max_output_tokens']);
    }
}
