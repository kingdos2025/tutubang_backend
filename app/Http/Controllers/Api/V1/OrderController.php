<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Payment;
use App\Models\UserMembership;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderController extends ApiController
{
    public function index(): JsonResponse
    {
        $query = $this->scopedQuery(Order::class, true)->with('plan');

        return $this->success(OrderResource::collection($query->orderByDesc('id')->paginate(20)));
    }

    public function show(int $id): JsonResponse
    {
        $order = $this->scopedQuery(Order::class, true)->with('plan')->findOrFail($id);

        return $this->success(new OrderResource($order));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:membership_plans,id',
            'payment_channel_id' => 'nullable|integer|exists:payment_channels,id',
        ]);

        $plan = MembershipPlan::findOrFail($data['plan_id']);
        $order = Order::create([
            'order_no' => 'XC'.now()->format('YmdHis').Str::upper(Str::random(6)),
            'tenant_id' => $this->tenantId(),
            'user_id' => $this->user()->id,
            'plan_id' => $plan->id,
            'amount' => $plan->price,
            'currency' => $plan->currency,
            'payment_channel_id' => $data['payment_channel_id'] ?? null,
            'expired_at' => now()->addMinutes(15),
            'meta' => ['plan_code' => $plan->code],
        ]);

        return $this->success(new OrderResource($order), '订单已创建', 201);
    }

    public function cancel(int $id): JsonResponse
    {
        $order = $this->scopedQuery(Order::class, true)->findOrFail($id);
        if ($order->status !== 'pending') {
            return $this->fail('订单状态不允许取消', 409);
        }
        $order->update(['status' => 'cancelled']);

        return $this->success(new OrderResource($order), '订单已取消');
    }

    /**
     * 支付回调：生产环境必须在此校验渠道签名后再标记成功。
     */
    public function callback(Request $request, WalletService $wallet): JsonResponse
    {
        $data = $request->validate([
            'order_no' => 'required|string|exists:orders,order_no',
            'external_id' => 'nullable|string|max:191',
            'status' => 'required|in:succeeded,failed',
            'payload' => 'nullable|array',
        ]);

        $order = Order::where('order_no', $data['order_no'])->firstOrFail();
        if ($order->status === 'paid') {
            return $this->success(new OrderResource($order), '订单已处理');
        }

        if ($data['status'] !== 'succeeded') {
            $order->update(['status' => 'failed']);

            return $this->success(new OrderResource($order), '支付失败');
        }

        DB::transaction(function () use ($order, $data, $wallet): void {
            $order->update(['status' => 'paid', 'paid_at' => now()]);
            Payment::create([
                'order_id' => $order->id,
                'channel_id' => $order->payment_channel_id,
                'external_id' => $data['external_id'] ?? null,
                'amount' => $order->amount,
                'currency' => $order->currency,
                'status' => 'succeeded',
                'raw_payload' => $data['payload'] ?? null,
                'paid_at' => now(),
            ]);

            $user = $order->user;
            $plan = $order->plan;
            if ($plan) {
                $start = $user->vip_until?->isFuture() ? $user->vip_until : now();
                $expires = $start->copy()->addDays($plan->duration_days);
                UserMembership::create([
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'started_at' => $start,
                    'expires_at' => $expires,
                    'order_id' => $order->id,
                ]);
                $user->update(['vip_until' => $expires]);
                $wallet->credit($user, 'diamonds', (int) $plan->bonus_diamonds, 'purchase', 'order', $order->id, $plan->name);
            }

            event(new ResourceChanged(
                resource: 'orders',
                action: 'paid',
                payload: ['id' => $order->id, 'order_no' => $order->order_no],
                tenantId: $order->tenant_id ? (int) $order->tenant_id : null,
                userId: $order->user_id,
            ));
        });

        return $this->success(new OrderResource($order->fresh()), '支付成功');
    }
}
