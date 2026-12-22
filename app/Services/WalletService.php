<?php

namespace App\Services;

use App\Events\WalletChanged;
use App\Models\CoinLot;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 钱包账本服务。
 *
 * - 钻石：充值获得，不过期；
 * - 金币：每次发放先生成独立批次（30 天到期），消费按最早到期 FEFO；
 * - 所有余额调整都以整数 100 为最小单位，并在同一事务内写钱包流水与广播。
 */
class WalletService
{
    public const POINT_STEP = 100;

    public function credit(
        User $user,
        string $asset,
        int $amount,
        string $reason = 'reward',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $description = null,
        ?string $idempotencyKey = null,
    ): WalletAccount {
        $this->assertAmount($asset, $amount);

        $wallet = DB::transaction(function () use ($user, $asset, $amount, $reason, $referenceType, $referenceId, $description, $idempotencyKey): WalletAccount {
            $wallet = $this->lockWallet($user);
            if ($idempotencyKey !== null && WalletTransaction::where('idempotency_key', $idempotencyKey)->exists()) {
                return $wallet->fresh();
            }

            if ($asset === 'coins') {
                $this->expireCoinsLocked($user, $wallet);
                $days = max(1, (int) config('billing.coin_expire_days', 30));
                $now = now();
                CoinLot::create([
                    'user_id' => $user->id,
                    'source_type' => $referenceType ?: $reason,
                    'source_id' => $referenceId !== null ? (string) $referenceId : null,
                    'idempotency_key' => $idempotencyKey,
                    'granted_amount' => $amount,
                    'remaining_amount' => $amount,
                    'locked_amount' => 0,
                    'granted_at' => $now,
                    'expires_at' => $now->copy()->addDays($days),
                    'status' => 'active',
                ]);
            }

            $balance = (int) $wallet->{$asset} + $amount;
            $wallet->{$asset} = $balance;
            $wallet->save();

            $this->syncUser($user, $wallet);

            WalletTransaction::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'credit',
                'asset' => $asset,
                'amount' => $amount,
                'balance_after' => $balance,
                'reason' => $reason,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'description' => $description,
                'idempotency_key' => $idempotencyKey,
                'created_by' => auth('sanctum')->id(),
            ]);

            event(new WalletChanged(
                userId: $user->id,
                asset: $asset,
                balance: $balance,
                delta: $amount,
                reason: $reason,
                tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
            ));

            return $wallet;
        });

        // 充值 / 奖励 / 后台调增到账后，优先自动抵扣 AI 透支欠款
        if ((int) ($wallet->billing_debt ?? 0) > 0) {
            $wallet = app(\App\Services\BillingService::class)->settleDebtForUser($user);
        }

        return $wallet;
    }

    public function debit(
        User $user,
        string $asset,
        int $amount,
        string $reason = 'consume',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $description = null,
        ?string $idempotencyKey = null,
    ): WalletAccount {
        $this->assertAmount($asset, $amount);

        return DB::transaction(function () use ($user, $asset, $amount, $reason, $referenceType, $referenceId, $description, $idempotencyKey): WalletAccount {
            $wallet = $this->lockWallet($user);
            if ($idempotencyKey !== null && WalletTransaction::where('idempotency_key', $idempotencyKey)->exists()) {
                return $wallet->fresh();
            }

            $this->expireCoinsLocked($user, $wallet);

            if ($asset === 'coins') {
                $left = $amount;
                $lots = CoinLot::query()
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->whereColumn('remaining_amount', '>', 'locked_amount')
                    ->orderBy('expires_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($lots as $lot) {
                    if ($left <= 0) {
                        break;
                    }
                    $available = (int) $lot->remaining_amount - (int) $lot->locked_amount;
                    $available = (int) (floor($available / self::POINT_STEP) * self::POINT_STEP);
                    if ($available <= 0) {
                        continue;
                    }
                    $take = min($left, $available);
                    $lot->remaining_amount = (int) $lot->remaining_amount - $take;
                    if ((int) $lot->remaining_amount <= 0) {
                        $lot->status = 'depleted';
                    }
                    $lot->save();
                    $left -= $take;
                }
                if ($left > 0) {
                    throw new RuntimeException('余额不足');
                }
                $balance = (int) $wallet->coins - $amount;
                if ($balance < 0) {
                    throw new RuntimeException('余额不足');
                }
                $wallet->coins = $balance;
                $wallet->save();
            } else {
                $available = (int) $wallet->diamonds - (int) $wallet->locked_diamonds;
                if ($available < $amount) {
                    throw new RuntimeException('余额不足');
                }
                $wallet->diamonds = (int) $wallet->diamonds - $amount;
                $wallet->save();
            }

            $this->syncUser($user, $wallet);
            $balance = (int) $wallet->{$asset};

            WalletTransaction::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'debit',
                'asset' => $asset,
                'amount' => -$amount,
                'balance_after' => $balance,
                'reason' => $reason,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'description' => $description,
                'idempotency_key' => $idempotencyKey,
                'created_by' => auth('sanctum')->id(),
            ]);

            event(new WalletChanged(
                userId: $user->id,
                asset: $asset,
                balance: $balance,
                delta: -$amount,
                reason: $reason,
                tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
            ));

            return $wallet;
        });
    }

    /** 锁定钱包行，调用方必须处于数据库事务中。 */
    public function lockWallet(User $user): WalletAccount
    {
        $wallet = WalletAccount::firstOrCreate(['user_id' => $user->id], [
            'currency' => 'USD',
            'diamonds' => 0,
            'coins' => 0,
        ]);

        return WalletAccount::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
    }

    public function syncUser(User $user, WalletAccount $wallet): void
    {
        $user->coins = (int) $wallet->coins;
        $user->diamonds = (int) $wallet->diamonds;
        $user->saveQuietly();
    }

    /**
     * 核销已到期金币批次中未被预授权冻结的部分。
     * 调用方必须已锁定钱包行；返回本次核销金额。
     */
    public function expireCoinsLocked(User $user, WalletAccount $wallet): int
    {
        $now = now();
        $lots = CoinLot::query()
            ->where('user_id', $user->id)
            ->where('expires_at', '<=', $now)
            ->where('remaining_amount', '>', 0)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $expiredTotal = 0;
        foreach ($lots as $lot) {
            $expirable = max(0, (int) $lot->remaining_amount - (int) $lot->locked_amount);
            if ($expirable <= 0) {
                if ($lot->status !== 'expired') {
                    $lot->status = 'expired';
                    $lot->save();
                }
                continue;
            }
            $expired = min($expirable, max(0, (int) $wallet->coins));
            if ($expired <= 0) {
                continue;
            }

            $wallet->coins = (int) $wallet->coins - $expired;
            $wallet->save();

            $lot->remaining_amount = (int) $lot->remaining_amount - $expired;
            $lot->status = ((int) $lot->remaining_amount <= (int) $lot->locked_amount) ? 'expired' : 'active';
            $lot->save();
            $expiredTotal += $expired;

            WalletTransaction::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'debit',
                'asset' => 'coins',
                'amount' => -$expired,
                'balance_after' => (int) $wallet->coins,
                'reason' => 'consume',
                'reference_type' => 'coin_lot_expire',
                'reference_id' => $lot->id,
                'description' => '金币到期自动核销（批次 #'.$lot->id.'）',
                'created_by' => null,
            ]);

            event(new WalletChanged(
                userId: $user->id,
                asset: 'coins',
                balance: (int) $wallet->coins,
                delta: -$expired,
                reason: 'expire',
                tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
            ));
        }

        if ($expiredTotal > 0) {
            $this->syncUser($user, $wallet);
        }

        return $expiredTotal;
    }

    /** 立即清理某用户已到期金币（钱包查询/发放/扣款前调用）。 */
    public function expireCoinsForUser(User $user): WalletAccount
    {
        return DB::transaction(function () use ($user): WalletAccount {
            $wallet = $this->lockWallet($user);
            $this->expireCoinsLocked($user, $wallet);

            return $wallet->fresh();
        });
    }

    /** 追加一条账本流水并广播余额变化；调用方负责更新钱包余额与事务。 */
    public function appendLedger(
        User $user,
        WalletAccount $wallet,
        string $asset,
        string $type,
        int $delta,
        string $reason,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $description = null,
        ?string $idempotencyKey = null,
    ): ?WalletTransaction {
        if ($idempotencyKey !== null && WalletTransaction::where('idempotency_key', $idempotencyKey)->exists()) {
            return null;
        }
        $transaction = WalletTransaction::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => $type,
            'asset' => $asset,
            'amount' => $delta,
            'balance_after' => (int) $wallet->{$asset},
            'reason' => $reason,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'description' => $description,
            'idempotency_key' => $idempotencyKey,
            'created_by' => auth('sanctum')->id(),
        ]);

        event(new WalletChanged(
            userId: $user->id,
            asset: $asset,
            balance: (int) $wallet->{$asset},
            delta: $delta,
            reason: $reason,
            tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
        ));

        return $transaction;
    }

    protected function assertAmount(string $asset, int $amount): void
    {
        if (! in_array($asset, ['diamonds', 'coins'], true)) {
            throw new RuntimeException('不支持的资产类型: '.$asset);
        }
        if ($amount <= 0 || $amount % self::POINT_STEP !== 0) {
            throw new RuntimeException('资产数量必须为 100 的正整数倍');
        }
    }
}
