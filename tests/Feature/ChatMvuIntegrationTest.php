<?php

namespace Tests\Feature;

use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\ModelPreset;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\MvuService;
use App\Services\PromptAssemblyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatMvuIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = null): User
    {
        return User::factory()->create([
            'name' => 'MVU 测试用户',
            'email' => $email ?: uniqid('mvu-user-', true).'@example.test',
            'role' => 'user',
            'status' => 'active',
        ]);
    }

    private function updateBlock(array $patches, string $analysis = '测试分析'): string
    {
        return "<UpdateVariable>\n<Analysis>{$analysis}</Analysis>\n<JSONPatch>".json_encode($patches, JSON_UNESCAPED_UNICODE)."</JSONPatch>\n</UpdateVariable>";
    }

    public function test_messages_endpoint_hides_legacy_update_blocks_and_returns_cumulative_snapshots(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'title' => '旧会话',
            'status' => 'active',
        ]);

        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '第一回合。'."\n".$this->updateBlock([
                ['op' => 'replace', 'path' => '/主角/魔力', 'value' => 100],
                ['op' => 'replace', 'path' => '/主角/姓名', 'value' => '雨宫灯'],
            ]),
            'status' => 'completed',
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '第二回合。'."\n".$this->updateBlock([
                ['op' => 'delta', 'path' => '/主角/魔力', 'value' => -30],
            ]),
            'status' => 'completed',
        ]);

        $response = $this->getJson("/api/v1/chats/{$session->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.content', '第一回合。')
            ->assertJsonPath('data.1.content', '第二回合。')
            ->assertJsonPath('data.0.mvu.state_after.主角.魔力', 100)
            ->assertJsonPath('data.1.mvu.state_after.主角.魔力', 70)
            ->assertJsonPath('data.1.mvu.state_after.主角.姓名', '雨宫灯');

        $response->assertJsonPath('data.1.mvu.analysis', '测试分析');
        $this->assertStringContainsString('<UpdateVariable>', ChatMessage::query()->firstOrFail()->content);
    }

    public function test_prompt_assembly_strips_old_update_blocks_and_injects_current_state(): void
    {
        $user = $this->makeUser();
        $session = ChatSession::create([
            'user_id' => $user->id,
            'title' => '提示词测试',
            'status' => 'active',
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '旧正文'."\n".$this->updateBlock([
                ['op' => 'replace', 'path' => '/主角/魔力', 'value' => 100],
            ]),
            'status' => 'completed',
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'user',
            'content' => '下一轮',
            'status' => 'completed',
        ]);

        $messages = app(PromptAssemblyService::class)->build($session);
        $historyContents = collect($messages)->whereIn('role', ['user', 'assistant'])->pluck('content')->implode("\n");
        $systemText = collect($messages)->where('role', 'system')->pluck('content')->implode("\n");

        $this->assertStringContainsString('旧正文', $historyContents);
        $this->assertStringNotContainsString('<UpdateVariable>', $historyContents);
        $this->assertStringContainsString('<status_current_variable>', $systemText);
        $this->assertStringContainsString('"魔力": 100', $systemText);
        $this->assertStringContainsString('<mvu_update_reminder>', $systemText);
        $this->assertLessThan(
            collect($messages)->search(fn (array $message): bool => $message['role'] === 'user' && $message['content'] === '下一轮'),
            collect($messages)->search(fn (array $message): bool => str_contains((string) $message['content'], '<status_current_variable>')),
        );
    }

    public function test_prompt_assembly_prefers_standard_st_global_order_group(): void
    {
        $user = $this->makeUser();
        $preset = ModelPreset::create([
            'name' => '顺序组测试',
            'prompts' => [
                ['identifier' => 'main', 'role' => 'system', 'content' => '标准顺序组主提示'],
                ['identifier' => 'format-guard', 'role' => 'system', 'content' => '每轮保留变量系统与状态栏格式'],
                ['identifier' => 'legacy-only', 'role' => 'system', 'content' => '旧兼容组提示'],
            ],
            'prompt_order' => [
                [
                    'character_id' => 100000,
                    'order' => [
                        ['identifier' => 'main', 'enabled' => true],
                        ['identifier' => 'legacy-only', 'enabled' => true],
                    ],
                ],
                [
                    'character_id' => 100001,
                    'order' => [
                        ['identifier' => 'main', 'enabled' => true],
                        ['identifier' => 'format-guard', 'enabled' => true],
                    ],
                ],
            ],
            'is_public' => true,
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'preset_id' => $preset->id,
            'title' => '标准全局顺序组',
            'status' => 'active',
        ]);

        $text = collect(app(PromptAssemblyService::class)->build($session))->pluck('content')->implode("\n");

        $this->assertStringContainsString('每轮保留变量系统与状态栏格式', $text);
        $this->assertStringNotContainsString('旧兼容组提示', $text);
    }

    public function test_prompt_assembly_falls_back_to_legacy_global_order_group(): void
    {
        $user = $this->makeUser();
        $preset = ModelPreset::create([
            'name' => '旧顺序组兼容测试',
            'prompts' => [
                ['identifier' => 'main', 'role' => 'system', 'content' => '旧全局组主提示'],
                ['identifier' => 'legacy-only', 'role' => 'system', 'content' => '旧兼容组提示'],
            ],
            'prompt_order' => [[
                'character_id' => 100000,
                'order' => [
                    ['identifier' => 'main', 'enabled' => true],
                    ['identifier' => 'legacy-only', 'enabled' => true],
                ],
            ]],
            'is_public' => true,
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'preset_id' => $preset->id,
            'title' => '旧全局顺序组',
            'status' => 'active',
        ]);

        $text = collect(app(PromptAssemblyService::class)->build($session))->pluck('content')->implode("\n");

        $this->assertStringContainsString('旧兼容组提示', $text);
    }

    public function test_prompt_assembly_injects_update_reminder_before_any_state_exists(): void
    {
        $user = $this->makeUser();
        $preset = ModelPreset::create([
            'name' => '空状态 MVU 测试',
            'prompts' => [
                ['identifier' => 'main', 'role' => 'system', 'content' => "角色主规则\nconst stat = getvar('stat_data') || {};"],
                ['identifier' => 'mvu-rules', 'role' => 'system', 'content' => '每轮正文后必须输出 <UpdateVariable> 变量块。'],
            ],
            'prompt_order' => [[
                'character_id' => 100001,
                'order' => [
                    ['identifier' => 'main', 'enabled' => true],
                    ['identifier' => 'mvu-rules', 'enabled' => true],
                    ['identifier' => 'chatHistory', 'enabled' => true],
                ],
            ]],
            'is_public' => true,
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'preset_id' => $preset->id,
            'title' => '空状态 MVU',
            'status' => 'active',
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'user',
            'content' => '开始',
            'status' => 'completed',
        ]);

        $messages = app(PromptAssemblyService::class)->build($session);
        $systemText = collect($messages)->where('role', 'system')->pluck('content')->implode("\n");
        $lastUserIndex = collect($messages)->search(
            fn (array $message): bool => $message['role'] === 'user' && $message['content'] === '开始'
        );
        $reminderIndex = collect($messages)->search(
            fn (array $message): bool => str_contains((string) $message['content'], '<mvu_update_reminder>')
        );

        $this->assertStringContainsString('<mvu_update_reminder>', $systemText);
        $this->assertStringNotContainsString('<status_current_variable>', $systemText);
        $this->assertNotFalse($reminderIndex);
        $this->assertLessThan($lastUserIndex, $reminderIndex);
    }

    public function test_messages_endpoint_bootstraps_preinitialized_kink_nodes_for_delta(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'title' => '性癖节点兼容测试',
            'status' => 'active',
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '正文。',
            'status' => 'completed',
            'meta' => ['mvu' => [
                'has_update' => true,
                'analysis' => '测试分析',
                'patches' => [
                    ['op' => 'delta', 'path' => '/主角/快感状态/性癖/胸部开发/经验', 'value' => 15],
                    ['op' => 'delta', 'path' => '/主角/快感状态/性癖/爱抚&前戏/经验', 'value' => 10],
                ],
                // 模拟旧版本已写入的过期警告；展示时应按新逻辑重新计算并清掉。
                'warnings' => [
                    '第 1 条 delta 目标不存在或不是数值：/主角/快感状态/性癖/胸部开发/经验',
                    '第 2 条 delta 目标不存在或不是数值：/主角/快感状态/性癖/爱抚&前戏/经验',
                ],
                'applied' => 0,
            ]],
        ]);

        $this->getJson("/api/v1/chats/{$session->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.content', '正文。')
            ->assertJsonPath('data.0.mvu.warnings', [])
            ->assertJsonPath('data.0.mvu.applied', 2)
            ->assertJsonPath('data.0.mvu.state_after.主角.快感状态.性癖.胸部开发.经验', 15)
            ->assertJsonPath('data.0.mvu.state_after.主角.快感状态.性癖.胸部开发.等级', 0)
            ->assertJsonPath('data.0.mvu.state_after.主角.快感状态.性癖.爱抚&前戏.经验', 10);
    }

    public function test_rebuild_rolls_state_back_after_the_last_assistant_floor_is_deleted(): void
    {
        $user = $this->makeUser();
        $session = ChatSession::create([
            'user_id' => $user->id,
            'title' => '回滚测试',
            'status' => 'active',
        ]);
        $first = ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '第一层',
            'status' => 'completed',
            'meta' => ['mvu' => [
                'has_update' => true,
                'analysis' => '创建',
                'patches' => [['op' => 'replace', 'path' => '/魔力', 'value' => 100]],
                'warnings' => [],
                'applied' => 1,
            ]],
        ]);
        $second = ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '第二层',
            'status' => 'completed',
            'meta' => ['mvu' => [
                'has_update' => true,
                'analysis' => '扣除',
                'patches' => [['op' => 'delta', 'path' => '/魔力', 'value' => -30]],
                'warnings' => [],
                'applied' => 1,
            ]],
        ]);

        $service = app(MvuService::class);
        $this->assertSame(70, $service->stateForSession($session)['魔力']);

        $second->delete();
        $this->assertSame(100, $service->rebuildSessionState($session)['魔力']);
    }

    public function test_second_assistant_reply_without_update_carries_forward_the_previous_state(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'title' => '状态延续测试',
            'status' => 'active',
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '第一轮正文。',
            'status' => 'completed',
            'meta' => ['mvu' => [
                'has_update' => true,
                'analysis' => '创建',
                'patches' => [['op' => 'replace', 'path' => '/主角/魔力', 'value' => 100]],
                'warnings' => [],
                'applied' => 1,
            ]],
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => '第二轮正文，模型这次没有输出变量块。',
            'status' => 'completed',
        ]);

        $this->getJson("/api/v1/chats/{$session->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.content', '第一轮正文。')
            ->assertJsonPath('data.0.mvu.has_update', true)
            ->assertJsonPath('data.0.mvu.state_after.主角.魔力', 100)
            ->assertJsonPath('data.1.content', '第二轮正文，模型这次没有输出变量块。')
            ->assertJsonPath('data.1.mvu.has_update', false)
            ->assertJsonPath('data.1.mvu.carried_forward', true)
            ->assertJsonPath('data.1.mvu.state_after.主角.魔力', 100)
            ->assertJsonPath('data.1.mvu.display', []);
    }

    public function test_send_stream_saves_cleaned_prose_meta_and_state(): void
    {
        $user = $this->makeUser();
        WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 100000,
        ]);
        $provider = ApiProvider::create([
            'name' => 'MVU 测试服务商',
            'driver' => 'custom',
            'base_url' => 'https://upstream.test/v1',
            'chat_base_url' => 'https://upstream.test/v1',
            'api_key_encrypted' => 'sk-test-mvu',
            'status' => 'active',
        ]);
        $connection = ApiConnection::create([
            'name' => 'MVU 测试连接',
            'api_provider_id' => $provider->id,
            'model_type' => ApiConnection::TYPE_CHAT,
            'default_model' => 'mvu-model',
            'status' => 'active',
            'priority' => 1,
            'billing_enabled' => true,
            'input_price' => 0.1,
            'output_price' => 0.2,
        ]);
        $preset = ModelPreset::create([
            'name' => 'MVU 测试预设',
            'parameters' => ['temperature' => 0.7, 'openai_max_tokens' => 2048],
            'prompts' => [
                ['identifier' => 'main', 'role' => 'system', 'content' => '直接按角色设定回复。'],
                ['identifier' => 'chatHistory', 'role' => 'system', 'content' => ''],
            ],
            'prompt_order' => [[
                'character_id' => 100000,
                'order' => [
                    ['identifier' => 'main', 'enabled' => true],
                    ['identifier' => 'chatHistory', 'enabled' => true],
                ],
            ]],
            'system_prompt' => '直接按角色设定回复。',
            'is_public' => true,
        ]);
        $session = ChatSession::create([
            'user_id' => $user->id,
            'preset_id' => $preset->id,
            'api_connection_id' => $connection->id,
            'title' => 'SSE MVU',
            'status' => 'active',
        ]);

        $rawReply = '故事正文。'."\n".$this->updateBlock([
            ['op' => 'replace', 'path' => '/主角/魔力', 'value' => 100],
            ['op' => 'replace', 'path' => '/进程/阶段', 'value' => '战后处理'],
            ['op' => 'delta', 'path' => '/主角/魔力', 'value' => -30],
        ]);
        $delta = json_encode([
            'model' => 'mvu-model',
            'choices' => [['delta' => ['content' => $rawReply], 'finish_reason' => null]],
        ], JSON_UNESCAPED_UNICODE);
        $done = json_encode([
            'model' => 'mvu-model',
            'choices' => [['delta' => [], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 10, 'total_tokens' => 30],
        ], JSON_UNESCAPED_UNICODE);
        Http::fake(fn () => Http::response("data: {$delta}\n\ndata: {$done}\n\ndata: [DONE]\n\n", 200, ['Content-Type' => 'text/event-stream']));
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/v1/chats/{$session->id}/messages", ['content' => '开始战斗']);
        $response->assertOk();
        $streamed = $response->streamedContent();
        $this->assertStringContainsString('"type":"done"', $streamed);

        $assistant = ChatMessage::query()->where('role', 'assistant')->latest('id')->firstOrFail();
        $this->assertSame('故事正文。', $assistant->content);
        $this->assertStringNotContainsString('<UpdateVariable>', $assistant->content);
        $this->assertSame(3, $assistant->meta['mvu']['applied']);
        $this->assertSame('测试分析', $assistant->meta['mvu']['analysis']);

        $state = app(MvuService::class)->stateForSession($session);
        $this->assertSame(70, $state['主角']['魔力']);
        $this->assertSame('战后处理', $state['进程']['阶段']);

        // 发给上游的历史内容和用户内容中不能再次出现原始变量块。
        Http::assertSent(function ($request) {
            $messages = $request->data()['messages'] ?? [];
            foreach ($messages as $message) {
                if (($message['role'] ?? '') === 'assistant'
                    && str_contains((string) ($message['content'] ?? ''), '<UpdateVariable>')) {
                    return false;
                }
            }

            return true;
        });
    }
}
