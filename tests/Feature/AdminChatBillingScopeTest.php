<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use App\Models\WalletAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminChatBillingScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cannot_list_or_open_another_users_session_in_regular_chat(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        WalletAccount::create([
            'user_id' => $admin->id,
            'currency' => 'USD',
            'coins' => 3900,
            'diamonds' => 10000,
        ]);
        $owner = User::factory()->create(['role' => 'user', 'status' => 'active']);
        WalletAccount::create([
            'user_id' => $owner->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 500,
        ]);

        $ownerSession = ChatSession::create([
            'user_id' => $owner->id,
            'title' => '演示用户的会话',
            'status' => 'active',
        ]);
        $ownerMessage = ChatMessage::create([
            'session_id' => $ownerSession->id,
            'user_id' => $owner->id,
            'role' => 'assistant',
            'content' => '属于演示用户的角色回复。',
            'status' => 'completed',
        ]);
        $adminSession = ChatSession::create([
            'user_id' => $admin->id,
            'title' => '管理员自己的会话',
            'status' => 'active',
        ]);

        Sanctum::actingAs($admin);

        $ids = collect($this->getJson('/api/v1/chats')->assertOk()->json('data'))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id);
        $this->assertContains($adminSession->id, $ids);
        $this->assertNotContains($ownerSession->id, $ids);

        // 普通对话接口全部按登录用户收紧，管理后台专用查看接口仍可正常读取。
        $this->getJson("/api/v1/chats/{$ownerSession->id}/messages")->assertNotFound();
        $this->postJson("/api/v1/chats/{$ownerSession->id}/messages/{$ownerMessage->id}/image", [
            'model' => 'image-01',
            'prompt' => 'test',
            'prompt_compiled' => true,
        ])->assertNotFound();
        $this->getJson("/api/v1/admin/chats/{$ownerSession->id}")->assertOk();

        // 被拒绝的请求不能从演示用户钱包产生任何费用或欠款。
        $ownerWallet = WalletAccount::where('user_id', $owner->id)->firstOrFail();
        $this->assertSame(500, (int) $ownerWallet->diamonds);
        $this->assertSame(0, (int) $ownerWallet->billing_debt);
        $this->assertDatabaseCount('ai_billing_records', 0);
    }
}
