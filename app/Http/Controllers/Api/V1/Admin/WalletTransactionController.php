<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\GenericResource;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * 管理台：用户钱包流水（消费 / 入账记录）查询与冲正。
 */
class WalletTransactionController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin();

        $query = WalletTransaction::query()->with(['user:id,name,email,role']);

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }
        if ($request->filled('asset')) {
            $query->where('asset', $request->string('asset')->toString());
        }
        if ($request->filled('type')) {
            $query->where('type', $request->string('type')->toString());
        }
        if ($request->filled('reason')) {
            $query->where('reason', $request->string('reason')->toString());
        }
        if ($request->filled('search')) {
            $keyword = '%'.$request->string('search')->toString().'%';
            $query->where(function ($q) use ($keyword): void {
                $q->where('description', 'like', $keyword)
                    ->orWhere('reference_type', 'like', $keyword)
                    ->orWhereHas('user', function ($u) use ($keyword): void {
                        $u->where('name', 'like', $keyword)->orWhere('email', 'like', $keyword);
                    });
            });
        }

        $perPage = min(max($request->integer('per_page', 50), 1), 100);

        return $this->success(GenericResource::collection(
            $query->orderByDesc('id')->paginate($perPage)
        ));
    }

    /**
     * 冲正管理员手动调整的流水：不删除原记录，追加一笔方向相反的流水并同步余额。
     */
    public function reverse(int $id, WalletService $wallet): JsonResponse
    {
        $this->requireAdmin();

        $transaction = WalletTransaction::query()->findOrFail($id);
        if ($transaction->reference_type !== 'admin') {
            return $this->fail('只能冲正管理员手动调整的流水', 422);
        }
        $alreadyReversed = WalletTransaction::query()
            ->where('reference_type', 'wallet_reversal')
            ->where('reference_id', $transaction->id)
            ->exists();
        if ($alreadyReversed) {
            return $this->fail('该流水已冲正，请勿重复操作', 409);
        }

        $amount = (int) $transaction->amount;
        if ($amount === 0) {
            return $this->fail('该流水金额为 0，无需冲正', 422);
        }

        $description = '冲正流水 #'.$transaction->id;
        if ($transaction->description) {
            $description .= ' · '.$transaction->description;
        }
        $description = mb_substr($description, 0, 512);

        try {
            $user = User::query()->findOrFail($transaction->user_id);
            if ($amount > 0) {
                $wallet->debit($user, (string) $transaction->asset, $amount, 'admin_adjust', 'wallet_reversal', $transaction->id, $description, 'wallet_reversal:'.$transaction->id);
            } else {
                $wallet->credit($user, (string) $transaction->asset, abs($amount), 'admin_adjust', 'wallet_reversal', $transaction->id, $description, 'wallet_reversal:'.$transaction->id);
            }
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        $this->audit('wallet.reverse', 'wallet_transaction', $transaction->id, [
            'user_id' => $transaction->user_id,
            'asset' => $transaction->asset,
            'type' => $transaction->type,
            'amount' => $amount,
        ]);

        return $this->success(null, '流水已冲正，余额已同步');
    }
}
