<?php

namespace Tests\Feature;

use App\Models\AiBillingRecord;
use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\MessageCreationService;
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

        $lock = $this->expectedRatingLock();
        $response->assertOk()
            ->assertJsonPath('data.prompt', $lock['prefix'].'anime girl, silver hair, rainy window, cinematic light')
            ->assertJsonPath('data.negative', 'lowres, extra fingers, '.$lock['negative'])
            ->assertJsonPath('data.summary', '雨夜窗边的银发少女')
            ->assertJsonPath('data.rating', $lock['rating'])
            ->assertJsonPath('data.rating_label', $lock['label']);
        Http::assertSentCount(1);
        $sent = Http::recorded();
        $systemPrompt = (string) ($sent[0][0]->data()['messages'][0]['content'] ?? '');
        $userPrompt = (string) ($sent[0][0]->data()['messages'][1]['content'] ?? '');
        $this->assertStringContainsString('智能自由视角', $systemPrompt);
        $this->assertStringContainsString('shouldDraw', $systemPrompt);
        $this->assertStringContainsString('本服务输出约定', $systemPrompt);
        $this->assertStringContainsString('本次固定尺度', $systemPrompt);
        $this->assertStringContainsString('本次编译固定为 '.$lock['label'], $systemPrompt);
        $this->assertStringContainsString('画面尺度：'.$lock['label'], $userPrompt);
        $this->assertStringNotContainsString('角色档案', $userPrompt);
        $this->assertStringNotContainsString('第一人称铁律', $systemPrompt);
        $this->assertStringNotContainsString('RENDER_PIPELINE_DAEMON', $systemPrompt);
        $this->assertFileExists(resource_path('prompts/image/rule-auto.txt'));
        $this->assertFileExists(resource_path('prompts/image/rule-1p.txt'));
        $this->assertFileExists(resource_path('prompts/image/service.txt'));
        $this->assertSame('settled', AiBillingRecord::query()->firstOrFail()->status);
        $this->assertSame(1, AiBillingRecord::query()->count());
    }

    public function test_storyboard_json_is_compiled_into_prompt_negative_and_summary(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::response($this->compileResponse(
                "```json\n".$this->storyboardJson([
                    [
                        'label' => '雨夜窗边她回头看向你',
                        'anchor' => ['text' => '她回头看向你'],
                        'scene' => 'sfw, 1girl, 1boy, hetero, indoors, 0.6::chalkboard, stacked chairs::, rain',
                        'negative' => 'multiple boys, text',
                        'characters' => [
                            [
                                'name_tag' => 'Hoshino Suzu (original)',
                                'base' => 'girl, silver hair',
                                'outfit' => 'white blouse',
                                'action' => 'on left, 1.25::source#looking back::, looking at another',
                                'uc' => 'jacket',
                            ],
                            [
                                'name_tag' => 'Lu Ming (original)',
                                'is_user' => true,
                                'base' => 'boy, black hair',
                                'outfit' => 'white shirt',
                                'action' => 'on right, 1.25::target#looking back::',
                                'uc' => 'hat, jacket',
                            ],
                        ],
                    ],
                ])."\n```"
            )),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.summary', '雨夜窗边她回头看向你')
            ->assertJsonPath('data.negative', 'multiple boys, text, jacket, hat, '.$this->expectedRatingLock()['negative']);
        $prompt = (string) $response->json('data.prompt');
        $this->assertStringStartsWith($this->expectedRatingLock()['prefix'], $prompt);
        $this->assertStringContainsString('0.6::chalkboard, stacked chairs::', $prompt);
        $this->assertStringContainsString('1.25::looking back::', $prompt);
        $this->assertStringNotContainsString('source#', $prompt);
        $this->assertStringNotContainsString('target#', $prompt);
        $this->assertSame(2, substr_count($prompt, ' | '));
        Http::assertSentCount(1);
        $this->assertSame('settled', AiBillingRecord::query()->firstOrFail()->status);
    }

    public function test_storyboard_json_picks_the_segment_whose_anchor_matches_the_story(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::response($this->compileResponse(
                $this->storyboardJson([
                    [
                        'label' => '咖啡馆里的闲聊',
                        'anchor' => ['text' => '这句不在正文里'],
                        'scene' => 'sfw, 1girl, cafe, window',
                        'negative' => 'rain',
                        'characters' => [
                            ['base' => 'girl, silver hair', 'outfit' => 'coat', 'action' => 'sitting'],
                        ],
                    ],
                    [
                        'label' => '雨夜窗边她回头看向你',
                        'anchor' => ['text' => '她回头看向你'],
                        'scene' => 'sfw, 1girl, solo, rainy window',
                        'negative' => 'cafe',
                        'characters' => [
                            ['base' => 'girl, silver hair', 'outfit' => 'white blouse', 'action' => 'looking back, looking at viewer'],
                        ],
                    ],
                ])
            )),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.summary', '雨夜窗边她回头看向你')
            ->assertJsonPath('data.negative', 'cafe, '.$this->expectedRatingLock()['negative']);
        $prompt = (string) $response->json('data.prompt');
        $this->assertStringContainsString('rainy window', $prompt);
        $this->assertStringNotContainsString('cafe', $prompt);
        $this->assertStringNotContainsString(' | ', $prompt);
    }

    public function test_character_dossier_is_added_to_the_compile_prompt_when_present(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        $message->update([
            'meta' => ['mvu' => [
                'has_update' => true,
                'analysis' => '换装',
                'patches' => [
                    ['op' => 'replace', 'path' => '/主角/姓名', 'value' => '雨宫灯'],
                    ['op' => 'replace', 'path' => '/主角/服装', 'value' => '白色衬衫'],
                    ['op' => 'replace', 'path' => '/主角/地点', 'value' => '雨夜窗边'],
                ],
                'warnings' => [],
                'applied' => 3,
            ]],
        ]);
        ChatMessage::create([
            'session_id' => $session->id,
            'user_id' => $user->id,
            'role' => 'assistant',
            'content' => '后来她换上了外套。',
            'status' => 'completed',
            'meta' => ['mvu' => [
                'has_update' => true,
                'analysis' => '再换装',
                'patches' => [
                    ['op' => 'replace', 'path' => '/主角/服装', 'value' => '黑色外套'],
                ],
                'warnings' => [],
                'applied' => 1,
            ]],
        ]);

        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::response($this->compileResponse(
                '{"prompt":"anime girl, white blouse","negative":"lowres","summary":"窗边"}'
            )),
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ])->assertOk();

        $userPrompt = (string) (Http::recorded()[0][0]->data()['messages'][1]['content'] ?? '');
        $this->assertStringContainsString('角色档案', $userPrompt);
        $this->assertStringContainsString('雨宫灯', $userPrompt);
        $this->assertStringContainsString('白色衬衫', $userPrompt);
        $this->assertStringContainsString('雨夜窗边', $userPrompt);
        $this->assertStringNotContainsString('黑色外套', $userPrompt);
    }

    public function test_invalid_json_output_is_retried_once_without_creating_two_charges(): void
    {
        [$user, $session, $message] = $this->makeCompileFixture();
        Http::fake([
            'https://gnai.rbq.my/chat/completions' => Http::sequence()
                ->push($this->compileResponse('抱歉，我忘记按要求输出 JSON 了。'))
                ->push($this->compileResponse($this->storyboardJson([
                    [
                        'label' => '雨夜窗边的银发少女',
                        'anchor' => ['text' => '她回头看向你'],
                        'scene' => 'sfw, 1girl, solo, rainy window',
                        'negative' => 'lowres, extra fingers',
                        'characters' => [
                            ['base' => 'girl, silver hair', 'outfit' => 'white blouse', 'action' => 'looking at viewer'],
                        ],
                    ],
                ]))),
        ]);

        Sanctum::actingAs($user);
        $response = $this->postJson("/api/v1/chats/{$session->id}/messages/{$message->id}/image/prompt", [
            'style' => 'anime',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.summary', '雨夜窗边的银发少女');
        $this->assertStringContainsString('rainy window', (string) $response->json('data.prompt'));
        $this->assertStringStartsWith($this->expectedRatingLock()['prefix'], (string) $response->json('data.prompt'));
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

    /** @return array{rating:string,label:string,prefix:string,negative:string} */
    protected function expectedRatingLock(): array
    {
        return match (MessageCreationService::IMAGE_PROMPT_RATING) {
            'sensitive' => [
                'rating' => 'sensitive',
                'label' => 'R 档',
                'prefix' => 'rating:sensitive, ',
                'negative' => 'nipples, exposed nipples, pussy, penis, uncensored, explicit',
            ],
            'explicit' => [
                'rating' => 'explicit',
                'label' => 'X 档',
                'prefix' => 'nsfw, rating:explicit, ',
                'negative' => 'censored, mosaic censoring, bar censor',
            ],
            default => [
                'rating' => 'sfw',
                'label' => '清水',
                'prefix' => 'sfw, ',
                'negative' => 'nipples, pussy, penis',
            ],
        };
    }

    /** @param  list<array<string, mixed>>  $segments */
    protected function storyboardJson(array $segments): string
    {
        return json_encode([
            'shouldDraw' => true,
            'reason' => '测试分镜',
            'segments' => $segments,
            'end_state' => ['place' => '窗边', 'time' => '雨夜', 'user_outfit' => '', 'marks' => []],
        ], JSON_UNESCAPED_UNICODE);
    }
}
