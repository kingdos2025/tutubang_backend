<?php

namespace Tests\Feature;

use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Task;
use App\Models\User;
use App\Models\UserTask;
use App\Models\WalletAccount;
use App\Services\OrderService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WalletDebtSettlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_coin_credit_settles_ai_debt_before_remaining_is_available(): void
    {
        $user = $this->makeDebtor();

        app(WalletService::class)->credit(
            $user,
            'coins',
            2000,
            'reward',
            'test_reward',
            1,
            '签到测试',
            'test:credit:coins',
        );

        $wallet = WalletAccount::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(1700, (int) $wallet->coins);
        $this->assertSame(0, (int) $wallet->billing_debt);
    }

    public function test_diamond_credit_settles_ai_debt(): void
    {
        $user = $this->makeDebtor();

        app(WalletService::class)->credit(
            $user,
            'diamonds',
            1000,
            'purchase',
            'test_purchase',
            1,
            '充值测试',
            'test:credit:diamonds',
        );

        $wallet = WalletAccount::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(700, (int) $wallet->diamonds);
        $this->assertSame(0, (int) $wallet->billing_debt);
    }

    public function test_task_claim_credits_points_and_settles_debt_in_same_request(): void
    {
        $user = $this->makeDebtor();
        $task = Task::create([
            'code' => 'test_daily_sign_in',
            'group_name' => '测试',
            'title' => '每日签到',
            'period' => 'daily',
            'trigger_type' => 'sign_in',
            'target_value' => 1,
            'reward_asset' => 'coins',
            'reward_amount' => 2000,
            'is_active' => true,
        ]);
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/tasks/sign-in')->assertOk();
        $userTask = UserTask::where('user_id', $user->id)
            ->where('task_id', $task->id)
            ->firstOrFail();
        $this->assertSame('claim', $userTask->status);

        $this->postJson('/api/v1/tasks/'.$task->id.'/claim')->assertOk();

        $wallet = WalletAccount::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(1700, (int) $wallet->coins);
        $this->assertSame(0, (int) $wallet->billing_debt);
        $this->assertSame('claimed', $userTask->fresh()->status);
    }

    public function test_paid_membership_order_credits_diamonds_and_settles_debt(): void
    {
        $user = $this->makeDebtor();
        $plan = MembershipPlan::create([
            'code' => 'test_plan',
            'name' => '测试套餐',
            'duration_days' => 30,
            'price' => 9.99,
            'currency' => 'USD',
            'bonus_diamonds' => 1000,
            'total_diamonds' => 1000,
            'daily_coins' => 0,
            'bonus_percent' => 0,
            'status' => 'active',
        ]);
        $order = Order::create([
            'order_no' => 'TEST-DEBT-0001',
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'amount' => 9.99,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        app(OrderService::class)->fulfill($order, app(WalletService::class), 'test-external-id');

        $wallet = WalletAccount::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(700, (int) $wallet->diamonds);
        $this->assertSame(0, (int) $wallet->billing_debt);
    }

    public function test_admin_wallet_topup_credits_diamonds_and_settles_debt(): void
    {
        $user = $this->makeDebtor();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/wallet/adjust', [
            'user_id' => $user->id,
            'asset' => 'diamonds',
            'amount' => 1000,
            'reason' => 'admin_adjust',
            'description' => '测试后台充值积分',
        ])->assertOk();

        $wallet = WalletAccount::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(700, (int) $wallet->diamonds);
        $this->assertSame(0, (int) $wallet->billing_debt);
    }

    protected function makeDebtor(): User
    {
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        WalletAccount::create([
            'user_id' => $user->id,
            'currency' => 'USD',
            'coins' => 0,
            'diamonds' => 0,
            'billing_debt' => 300,
        ]);

        return $user;
    }
}
