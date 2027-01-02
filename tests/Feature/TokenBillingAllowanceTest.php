<?php

namespace Tests\Feature;

use App\Exceptions\BillingException;
use App\Models\AiBillingRecord;
use App\Models\AiModelPrice;
use App\Models\User;
use App\Models\WalletAccount;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenBillingAllowanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_token_generation_is_not_blocked_by_max_output_estimate(): void
    {
        [$user, $wallet] = $this->makeUserWithDiamonds(20700);

        $record = app(BillingService::class)->holdTokenUsage(
            $user,
            'test-chat',
            'chat',
            [['role' => 'user', 'content' => '测试消息']],
            655355,
            'test:token:allow-positive-balance',
            'chat',
        );

        $this->assertSame('held', $record->status);
        $this->assertSame(0, (int) $record->estimated_points);
        $this->assertSame(20700, (int) $wallet->fresh()->diamonds);
        $this->assertSame(0, (int) $wallet->fresh()->billing_debt);
    }

    public function test_token_settlement_charges_actual_usage_only(): void
    {
        [$user, $wallet] = $this->makeUserWithDiamonds(20700);
        $billing = app(BillingService::class);
        $record = $billing->holdTokenUsage(
            $user,
            'test-chat',
            'chat',
            [['role' => 'user', 'content' => '测试消息']],
            655355,
            'test:token:actual-usage',
            'chat',
        );

        $billed = $billing->settleToken($record->id, [
            'input_tokens' => 100,
            'output_tokens' => 50,
        ]);

        $this->assertSame('settled', $billed->status);
        $this->assertSame(100, (int) $billed->rounded_points);
        $this->assertSame(100, (int) $billed->charged_diamonds);
        $this->assertSame(0, (int) $billed->overdraft_points);
        $this->assertSame(20600, (int) $wallet->fresh()->diamonds);
        $this->assertSame(0, (int) $wallet->fresh()->billing_debt);
    }

    public function test_token_generation_still_requires_positive_available_balance(): void
    {
        [$user, $wallet] = $this->makeUserWithDiamonds(0);

        try {
            app(BillingService::class)->holdTokenUsage(
                $user,
                'test-chat',
                'chat',
                [['role' => 'user', 'content' => '测试消息']],
                4096,
                'test:token:zero-balance',
                'chat',
            );
            $this->fail('可用积分为 0 时不应允许发起文字生成');
        } catch (BillingException $exception) {
            $this->assertSame(402, $exception->status);
            $this->assertStringContainsString('可用积分为 0', $exception->getMessage());
        }

        $this->assertSame(0, (int) $wallet->fresh()->diamonds);
        $this->assertDatabaseCount('ai_billing_records', 0);
    }

    public function test_fixed_price_media_still_checks_balance(): void
    {
        [$user, $wallet] = $this->makeUserWithDiamonds(100);
        AiModelPrice::create([
            'model_type' => 'image',
            'model' => 'test-image',
            'provider' => 'test',
            'unit_price' => 1,
            'unit_seconds' => 1,
            'is_active' => true,
        ]);

        try {
            app(BillingService::class)->holdMediaUsage(
                $user,
                'test-image',
                'image',
                1,
                'test:image:insufficient',
                'image',
            );
            $this->fail('固定单价的生图在可用余额与透支额度不足时应被拦截');
        } catch (BillingException $exception) {
            $this->assertSame(402, $exception->status);
            $this->assertStringContainsString('本次需要 10000 积分', $exception->getMessage());
        }

        $this->assertSame(0, AiBillingRecord::count());
        $this->assertSame(100, (int) $wallet->fresh()->diamonds);
    }

    /** @return array{0: User, 1: WalletAccount} */
    protected function makeUserWithDiamonds(int $diamonds): array
    {
        AiModelPrice::create([
            'model_type' => 'chat',
            'model' => 'test-chat',
            'provider' => 'test',
            'input_price' => 0.15,
            'output_price' => 0.60,
            'cache_read_price' => 0.015,
            'is_active' => true,
        ]);
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $wallet = WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => $diamonds,
            'billing_debt' => 0,
        ]);

        return [$user, $wallet];
    }
}
