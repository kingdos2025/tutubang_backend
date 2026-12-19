<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends ApiController
{
    public function show(): JsonResponse
    {
        $user = $this->user();
        $wallet = WalletAccount::firstOrCreate(['user_id' => $user->id]);

        return $this->success(new GenericResource($wallet->loadMissing('user')));
    }

    public function transactions(): JsonResponse
    {
        $user = $this->user();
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
