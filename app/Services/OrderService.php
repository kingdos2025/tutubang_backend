<?php

namespace App\Services;

use App\Events\ResourceChanged;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Models\UserMembership;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 订单履约：把 pending 订单原子地推进为 paid，并发放会员时长与赠送钻石。
 * 只有经过渠道验签 / 链上校验的支付结果才允许调用这里。
 */
class OrderService
{
    public function fulfill(Order $order, WalletService $wallet, ?string $externalId = null, ?array $rawPayload = null): Order
    {
        return DB::transaction(function () use ($order, $wallet, $externalId, $rawPayload): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return $locked;
            }
            if ($locked->status !== 'pending') {
                throw new RuntimeException('订单状态不可支付');
            }
            if ($externalId) {
                $duplicated = Payment::query()
                    ->where('external_id', $externalId)
                    ->where('status', 'succeeded')
                    ->where('order_id', '!=', $locked->id)
                    ->exists();
                if ($duplicated) {
                    throw new RuntimeException('该交易哈希已被其他订单使用');
                }
            }

            $locked->update(['status' => 'paid', 'paid_at' => now()]);
            Payment::updateOrCreate(
                ['order_id' => $locked->id],
                [
                    'channel_id' => $locked->payment_channel_id,
                    'external_id' => $externalId,
                    'amount' => $locked->amount,
                    'currency' => $locked->currency,
                    'status' => 'succeeded',
                    'raw_payload' => $rawPayload,
                    'paid_at' => now(),
                ],
            );

            $plan = $locked->plan_id ? MembershipPlan::find($locked->plan_id) : null;
            $user = User::find($locked->user_id);
            if ($plan && $user) {
                $start = $user->vip_until && $user->vip_until->isFuture() ? $user->vip_until : now();
                $expires = $start->copy()->addDays((int) $plan->duration_days);
                UserMembership::create([
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'started_at' => $start,
                    'expires_at' => $expires,
                    'order_id' => $locked->id,
                ]);
                $user->update(['vip_until' => $expires]);
                $bonus = (int) $plan->bonus_diamonds;
                if ($bonus > 0) {
                    $wallet->credit($user, 'diamonds', $bonus, 'purchase', 'order', $locked->id, $plan->name.' 赠送钻石', 'order:'.$locked->id.':diamonds');
                }
            }

            event(new ResourceChanged(
                resource: 'orders',
                action: 'paid',
                payload: ['id' => $locked->id, 'order_no' => $locked->order_no],
                tenantId: $locked->tenant_id ? (int) $locked->tenant_id : null,
                userId: $locked->user_id,
            ));

            return $locked->fresh();
        });
    }
}
