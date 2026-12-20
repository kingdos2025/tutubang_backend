<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * 1. 历史钻石/金币余额规范为 100 的倍数（向上补足零头）。
     * 2. 历史金币余额转为一条 30 天有效的期初批次，从此开始执行到期规则。
     * 3. 清理旧版遗留的 locked 字段（新预授权由 ai_billing_records 管理）。
     */
    public function up(): void
    {
        $now = now();
        $expiresAt = $now->copy()->addDays((int) config('billing.coin_expire_days', 30));

        DB::table('wallet_accounts')->orderBy('id')->chunkById(200, function ($wallets) use ($now, $expiresAt): void {
            foreach ($wallets as $wallet) {
                $coins = (int) $wallet->coins;
                $diamonds = (int) $wallet->diamonds;
                $normalizedCoins = $coins > 0 ? (int) (ceil($coins / 100) * 100) : 0;
                $normalizedDiamonds = $diamonds > 0 ? (int) (ceil($diamonds / 100) * 100) : 0;

                DB::table('wallet_accounts')->where('id', $wallet->id)->update([
                    'coins' => $normalizedCoins,
                    'diamonds' => $normalizedDiamonds,
                    'locked_coins' => 0,
                    'locked_diamonds' => 0,
                    'updated_at' => $now,
                ]);
                DB::table('users')->where('id', $wallet->user_id)->update([
                    'coins' => $normalizedCoins,
                    'diamonds' => $normalizedDiamonds,
                ]);

                if ($normalizedCoins <= 0) {
                    continue;
                }
                $key = 'migration:coin:'.$wallet->id;
                $exists = DB::table('coin_lots')->where('idempotency_key', $key)->exists();
                if ($exists) {
                    continue;
                }
                DB::table('coin_lots')->insert([
                    'user_id' => $wallet->user_id,
                    'source_type' => 'migration',
                    'source_id' => (string) $wallet->id,
                    'idempotency_key' => $key,
                    'granted_amount' => $normalizedCoins,
                    'remaining_amount' => $normalizedCoins,
                    'locked_amount' => 0,
                    'granted_at' => $now,
                    'expires_at' => $expiresAt,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        DB::table('coin_lots')->where('source_type', 'migration')->delete();
    }
};
