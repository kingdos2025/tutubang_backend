<?php

namespace Tests\Feature;

use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ImagePromptSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ImagePromptSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_setting_follows_current_chat_model(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/admin/image-prompt-setting')
            ->assertOk()
            ->assertJsonPath('data.follow_chat_model', true);
    }

    public function test_admin_can_switch_to_custom_connection_and_model(): void
    {
        $connection = $this->chatConnection();
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/v1/admin/image-prompt-setting', [
            'follow_chat_model' => false,
            'api_connection_id' => $connection->id,
            'model' => 'deepseek-v4.1-flash',
        ])
            ->assertOk()
            ->assertJsonPath('data.follow_chat_model', false)
            ->assertJsonPath('data.api_connection_id', $connection->id)
            ->assertJsonPath('data.model', 'deepseek-v4.1-flash');

        $this->assertDatabaseHas('image_prompt_settings', [
            'tenant_id' => null,
            'follow_chat_model' => 0,
            'api_connection_id' => $connection->id,
            'model' => 'deepseek-v4.1-flash',
        ]);

        // 重新打开跟随开关时保留自定义值，下次关闭仍可继续使用。
        $this->putJson('/api/v1/admin/image-prompt-setting', [
            'follow_chat_model' => true,
            'api_connection_id' => $connection->id,
            'model' => 'deepseek-v4.1-flash',
        ])->assertOk()->assertJsonPath('data.follow_chat_model', true);

        $setting = ImagePromptSetting::query()->firstOrFail();
        $this->assertSame($connection->id, $setting->api_connection_id);
        $this->assertSame('deepseek-v4.1-flash', $setting->model);
    }

    public function test_custom_mode_requires_a_chat_connection_and_model(): void
    {
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/v1/admin/image-prompt-setting', [
            'follow_chat_model' => false,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['api_connection_id', 'model']);
    }

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'status' => 'active']);
    }

    protected function chatConnection(): ApiConnection
    {
        $provider = ApiProvider::create([
            'name' => '自定义编译服务商',
            'driver' => 'custom',
            'base_url' => 'https://custom-compile.test/v1',
            'api_key_encrypted' => 'custom-key',
            'status' => 'active',
        ]);

        return ApiConnection::create([
            'name' => '自定义编译连接',
            'api_provider_id' => $provider->id,
            'model_type' => 'chat',
            'default_model' => 'deepseek-v4.1-flash',
            'input_price' => 1,
            'output_price' => 2,
            'billing_enabled' => true,
            'status' => 'active',
            'priority' => 5,
        ]);
    }
}
