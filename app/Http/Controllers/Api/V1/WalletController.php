<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\CoinLot;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use App\Services\BillingService;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends ApiController
{
    public function show(): JsonResponse
    {
        $user = $this->user();
        // 查看钱包时先自动抵扣透支欠款，保证展示的是结清欠款后的可用积分
        $wallet = app(BillingService::class)->settleDebtForUser($user);
        $lots = CoinLot::query()
            ->where('user_id', $user->id)
            ->where('remaining_amount', '>', 0)
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->orderBy('id')
            ->get();
        $data = (new GenericResource($wallet->loadMissing('user')))->resolve();
        $data['available_coins'] = max(0, (int) $wallet->coins - (int) $wallet->locked_coins);
        $data['available_diamonds'] = max(0, (int) $wallet->diamonds - (int) $wallet->locked_diamonds);
        $data['billing_debt'] = max(0, (int) ($wallet->billing_debt ?? 0));
        $data['available_points'] = max(0, $data['available_coins'] + $data['available_diamonds'] - $data['billing_debt']);
        $data['overdraft_limit_points'] = app(BillingService::class)->overdraftLimitPoints();
        $data['coin_expires_at'] = optional($lots->first())->expires_at?->toISOString();
        $data['coin_lots'] = $lots->map(fn (CoinLot $lot): array => [
            'id' => $lot->id,
            'remaining_amount' => (int) $lot->remaining_amount,
            'expires_at' => optional($lot->expires_at)->toISOString(),
        ])->values();

        return $this->success($data);
    }

    public function transactions(): JsonResponse
    {
        $user = $this->user();
        app(WalletService::class)->expireCoinsForUser($user);
        $query = WalletTransaction::where('user_id', $user->id);

        if (request()->filled('asset')) {
            $query->where('asset', request()->string('asset')->toString());
        }
        if (request()->filled('type')) {
            $query->where('type', request()->string('type')->toString());
        }

        return $this->success(GenericResource::collection(
            $query->orderByDesc('id')->paginate(min(max(request()->integer('per_page', 20), 1), 100))
        ));
    }

    public function adjust(Request $request, WalletService $wallet): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'asset' => 'required|in:diamonds,coins',
            'amount' => 'required|integer|not_in:0',
            'reason' => 'nullable|in:purchase,reward,consume,refund,membership,admin_adjust',
            'description' => 'nullable|string|max:512',
        ]);
        $user = User::findOrFail($data['user_id']);
        $amount = (int) $data['amount'];
        if (abs($amount) % 100 !== 0) {
            return $this->fail('资产最小单位为 100，调整数量必须为 100 的整数倍', 422);
        }

        try {
            $service = $amount > 0
                ? $wallet->credit($user, $data['asset'], $amount, $data['reason'] ?? 'admin_adjust', 'admin', $user->id, $data['description'] ?? null)
                : $wallet->debit($user, $data['asset'], abs($amount), $data['reason'] ?? 'admin_adjust', 'admin', $user->id, $data['description'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        $this->audit('wallet.adjust', 'wallet', $service->id, $data);

        return $this->success(new GenericResource($service), '余额已调整');
    }
}
