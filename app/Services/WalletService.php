<?php

namespace App\Services;

use App\Events\WalletChanged;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

class WalletService
{
    public function credit(
        User $user,
        string $asset,
        int $amount,
        string $reason = 'reward',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $description = null,
    ): WalletAccount {
        return $this->adjust($user, $asset, abs($amount), 'credit', $reason, $referenceType, $referenceId, $description);
    }

    public function debit(
        User $user,
        string $asset,
        int $amount,
        string $reason = 'consume',
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $description = null,
    ): WalletAccount {
        return $this->adjust($user, $asset, -abs($amount), 'debit', $reason, $referenceType, $referenceId, $description);
    }

    protected function adjust(
        User $user,
        string $asset,
        int $delta,
        string $type,
        string $reason,
        ?string $referenceType,
        ?int $referenceId,
        ?string $description,
    ): WalletAccount {
        if (! in_array($asset, ['diamonds', 'coins'], true)) {
            throw new \InvalidArgumentException('不支持的资产类型: '.$asset);
        }

        return DB::transaction(function () use ($user, $asset, $delta, $type, $reason, $referenceType, $referenceId, $description): WalletAccount {
            $wallet = WalletAccount::firstOrCreate(['user_id' => $user->id], [
                'currency' => 'USD',
                'diamonds' => 0,
                'coins' => 0,
            ]);
            // 行锁：钱包余额是读-改-写，必须在事务内串行化，避免并发入账 / 扣款丢更新。
            $wallet = WalletAccount::whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $balance = (int) $wallet->{$asset} + $delta;
            if ($balance < 0) {
                throw new \RuntimeException('余额不足');
            }

            $wallet->{$asset} = $balance;
            $wallet->save();

            $user->{$asset} = $balance;
            $user->saveQuietly();

            WalletTransaction::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => $type,
                'asset' => $asset,
                'amount' => $delta,
                'balance_after' => $balance,
                'reason' => $reason,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'description' => $description,
                'created_by' => auth('sanctum')->id(),
            ]);

            event(new WalletChanged(
                userId: $user->id,
                asset: $asset,
                balance: $balance,
                delta: $delta,
                reason: $reason,
                tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
            ));

            return $wallet;
        });
    }
}
