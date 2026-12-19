<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 修复 users.diamonds / users.coins 与 wallet_accounts.diamonds / coins 不一致。
 *
 * 背景：
 *   users 表与 wallet_accounts 表各存一份余额（前者是冗余字段，后者是钱包账户）。
 *   WalletService::credit/debit 在事务内会同步写入两者，但历史数据存在只写一边的残留：
 *   - XiangcaoContentSeeder 建创作者账号时直接给 users.diamonds/coins 赋值，
 *     却把 wallet_accounts 初始化为 0 —— 导致管理台钱包面板显示余额为 0。
 *
 * 修复策略（只补不改）：
 *   以「有流水记录的用户」为准 —— 这类用户的 wallet_accounts 是被 WalletService 正确维护过的，
 *   余额可信，直接把 users 上的冗余字段对齐过去。
 *   没有流水的用户，钱包侧是初始状态，直接把 wallet_accounts 对齐到 users 上的值。
 *
 * 幂等：重复执行不会改变已经一致的数据。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wallet_accounts') || ! Schema::hasTable('wallet_transactions')) {
            return;
        }

        $users = DB::table('users')
            ->select('id', 'diamonds', 'coins')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        foreach ($users as $user) {
            $wallet = DB::table('wallet_accounts')->where('user_id', $user->id)->first();

            if (! $wallet) {
                // 从未建立钱包账户：补建，余额取 users 上的值
                DB::table('wallet_accounts')->insert([
                    'user_id' => $user->id,
                    'currency' => 'USD',
                    'diamonds' => (int) $user->diamonds,
                    'coins' => (int) $user->coins,
                    'locked_diamonds' => 0,
                    'locked_coins' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                continue;
            }

            $hasTransactions = DB::table('wallet_transactions')
                ->where('user_id', $user->id)
                ->exists();

            if ($hasTransactions) {
                // 有流水：钱包账本是权威源，把 users 冗余字段对齐过去
                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'diamonds' => (int) $wallet->diamonds,
                        'coins' => (int) $wallet->coins,
                    ]);

                continue;
            }

            // 无流水：钱包账户是初始态，把钱包对齐到 users 上已有的值
            $walletMatches = (int) $wallet->diamonds === (int) $user->diamonds
                && (int) $wallet->coins === (int) $user->coins;

            if (! $walletMatches) {
                DB::table('wallet_accounts')
                    ->where('user_id', $user->id)
                    ->update([
                        'diamonds' => (int) $user->diamonds,
                        'coins' => (int) $user->coins,
                    ]);
            }
        }
    }

    public function down(): void
    {
        // 回填不可逆：users 与 wallet_accounts 两份余额已对齐，
        // 无法还原到「只写一边」的中间状态。
    }
};
