<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Order;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * 大使中心：邀请统计 + 返现/返钻统计（全部基于真实数据实时计算）。
 *  - 邀请记录：users.invited_by = 当前用户
 *  - 返现/返钻：被邀请人的已支付订单（orders.status = paid）
 *  - 返现率 25%（可提现 USDT），返钻率 50%
 */
class AmbassadorController extends ApiController
{
    public const CASHBACK_RATE = 0.25;

    public const DIAMOND_RATE = 0.50;

    public function stats(): JsonResponse
    {
        $user = $this->user();

        $invited = User::query()
            ->where('invited_by', $user->id)
            ->orderByDesc('id')
            ->get(['id', 'name', 'created_at']);

        $invitedIds = $invited->pluck('id');

        $orders = $invitedIds->isEmpty()
            ? collect()
            : Order::query()
                ->whereIn('user_id', $invitedIds)
                ->where('status', 'paid')
                ->with(['plan', 'user:id,name'])
                ->orderByDesc('id')
                ->get();

        $paidByUser = $orders->groupBy('user_id')->map(fn ($rows): float => (float) $rows->sum('amount'));
        $totalPaid = (float) $orders->sum('amount');
        $withdrawable = round($totalPaid * self::CASHBACK_RATE, 2);
        $diamondRebate = round($totalPaid * self::DIAMOND_RATE, 2);

        $inviteRecords = $invited->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'joined_at' => optional($u->created_at)->toISOString(),
            'paid_amount' => round((float) ($paidByUser[$u->id] ?? 0), 2),
            'status' => ($paidByUser[$u->id] ?? 0) > 0 ? 'valid' : 'registered',
        ])->values();

        $commissionRecords = $orders->map(fn (Order $o) => [
            'order_no' => $o->order_no,
            'user_name' => optional($o->user)->name ?? ('用户#'.$o->user_id),
            'plan_name' => optional($o->plan)->name ?? '会员套餐',
            'amount' => (float) $o->amount,
            'commission' => round((float) $o->amount * self::CASHBACK_RATE, 2),
            'diamond_rebate' => round((float) $o->amount * self::DIAMOND_RATE, 2),
            'paid_at' => optional($o->paid_at)->toISOString(),
            'status' => 'settled',
        ])->values();

        $code = $user->invite_code;

        return $this->success([
            'invite_code' => $code,
            'links' => [
                'mini_app' => rtrim((string) config('app.url'), '/').'/?ref='.$code,
                'web' => rtrim((string) config('app.url'), '/').'/?ref='.$code,
            ],
            'rates' => [
                'cashback' => (int) round(self::CASHBACK_RATE * 100),
                'diamond' => (int) round(self::DIAMOND_RATE * 100),
            ],
            'stats' => [
                'invited_count' => $inviteRecords->count(),
                'valid_invited_count' => $inviteRecords->where('status', 'valid')->count(),
                'paid_order_count' => $orders->count(),
                'total_paid' => round($totalPaid, 2),
                'withdrawable' => $withdrawable,
                'cumulative_income' => $withdrawable,
                'diamond_rebate' => $diamondRebate,
            ],
            'invite_records' => $inviteRecords,
            'commission_records' => $commissionRecords,
        ]);
    }
}
