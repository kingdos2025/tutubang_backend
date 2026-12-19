<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\OrderResource;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentChannel;
use App\Services\OrderService;
use App\Services\UsdtPaymentService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class OrderController extends ApiController
{
    /** GET /orders —— 当前用户的订单（最新在前） */
    public function index(): JsonResponse
    {
        $perPage = min(max(request()->integer('per_page', 20), 1), 100);
        $items = $this->scopedQuery(Order::class, true)
            ->with('plan')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->getCollection();

        return $this->success(OrderResource::collection($items));
    }

    public function show(int $id): JsonResponse
    {
        $order = $this->scopedQuery(Order::class, true)->with('plan')->findOrFail($id);

        return $this->success(new OrderResource($order));
    }

    /** GET /payment-options —— 用户侧可用的充值渠道（只返回公开信息，不下发 api_key） */
    public function paymentOptions(UsdtPaymentService $usdt): JsonResponse
    {
        $user = $this->user();
        $channels = PaymentChannel::query()
            ->where('enabled', true)
            ->whereIn('driver', ['manual', UsdtPaymentService::DRIVER])
            ->where(function ($q) use ($user): void {
                $q->whereNull('tenant_id');
                if ($user?->tenant_id) {
                    $q->orWhere('tenant_id', $user->tenant_id);
                }
            })
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->filter(fn (PaymentChannel $channel): bool => $channel->driver === UsdtPaymentService::DRIVER)
            ->values();

        $public = [];
        foreach ($channels as $channel) {
            try {
                $config = $usdt->configFor($channel);
            } catch (RuntimeException $e) {
                // 未配置完整收款信息的渠道不对用户展示
                continue;
            }
            $public[] = [
                'id' => $channel->id,
                'code' => $channel->code,
                'name' => $channel->name,
                'driver' => $channel->driver,
                'network' => $config['network'],
                'currency' => 'USDT',
                'rate' => $config['rate'],
                'confirmations' => $config['confirmations'],
                'contract' => $config['contract'],
            ];
        }

        return $this->success([
            'usdt_available' => count($public) > 0,
            'channels' => $public,
        ]);
    }

    /**
     * 创建会员订单。目前仅接入 USDT (TRC-20)：订单创建后返回收款地址、应付 USDT 与有效期。
     */
    public function store(Request $request, UsdtPaymentService $usdt): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'required|integer',
            'payment_channel_id' => 'nullable|integer',
        ]);
        $user = $this->user();
        $plan = MembershipPlan::query()
            ->where('status', 'active')
            ->where(function ($q) use ($user): void {
                $q->whereNull('tenant_id');
                if ($user?->tenant_id) {
                    $q->orWhere('tenant_id', $user->tenant_id);
                }
            })
            ->find($data['plan_id']);
        if (! $plan) {
            return $this->fail('套餐不存在或已下架', 422);
        }

        $candidates = PaymentChannel::query()
            ->where('enabled', true)
            ->whereIn('driver', ['manual', UsdtPaymentService::DRIVER])
            ->where(function ($q) use ($user): void {
                $q->whereNull('tenant_id');
                if ($user?->tenant_id) {
                    $q->orWhere('tenant_id', $user->tenant_id);
                }
            })
            ->orderBy('priority')
            ->orderBy('id');
        $channels = $candidates->get()
            ->filter(fn (PaymentChannel $channel): bool => $channel->driver === UsdtPaymentService::DRIVER)
            ->values();
        $channel = ! empty($data['payment_channel_id'])
            ? $channels->firstWhere('id', (int) $data['payment_channel_id'])
            : $channels->first();
        if (! $channel) {
            return $this->fail('USDT 充值渠道尚未开通，请联系管理员在后台「支付渠道」配置 USDT (TRC-20) 收款地址并启用', 503);
        }

        try {
            $quote = $usdt->quote($channel, (float) $plan->price);
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), 503);
        }

        $order = Order::create([
            'order_no' => 'XC'.now()->format('YmdHis').Str::upper(Str::random(6)),
            'tenant_id' => $this->tenantId(),
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'amount' => $plan->price,
            'currency' => $plan->currency,
            'status' => 'pending',
            'payment_channel_id' => $channel->id,
            'expired_at' => now()->addMinutes(30),
            'meta' => [
                'kind' => 'membership',
                'plan_code' => $plan->code,
                'plan_name' => $plan->name,
                'pay_asset' => 'USDT',
                'pay_network' => $quote['network'],
                'pay_address' => $quote['address'],
                'pay_contract' => $quote['contract'],
                'pay_rate' => $quote['rate'],
                'pay_amount' => $quote['amount'],
                'pay_units' => $quote['units'],
                'confirmations_required' => $quote['confirmations'],
            ],
        ]);

        return $this->success(new OrderResource($order->fresh()->load('plan')), '订单已创建，请在 30 分钟内完成 USDT 转账', 201);
    }

    public function cancel(int $id): JsonResponse
    {
        $order = $this->scopedQuery(Order::class, true)->findOrFail($id);
        if ($order->status !== 'pending') {
            return $this->fail('订单状态不允许取消', 409);
        }
        $order->update(['status' => 'cancelled']);

        return $this->success(new OrderResource($order->load('plan')), '订单已取消');
    }

    /**
     * 提交 USDT 交易哈希并由服务端向 TRON 链上查证（TronGrid），不信任客户端“已支付”声明。
     * 同一订单可重复调用：确认数不足时返回 pending，前端可轮询直到到账。
     */
    public function submitTx(int $id, Request $request, UsdtPaymentService $usdt, OrderService $orders, WalletService $wallet): JsonResponse
    {
        $data = $request->validate([
            'txid' => ['required', 'string', 'max:128'],
        ]);
        try {
            $txid = $usdt->normalizeTxid($data['txid']);
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }
        $order = $this->scopedQuery(Order::class, true)->with('plan')->findOrFail($id);

        if ($order->status === 'paid') {
            return $this->success([
                'order' => new OrderResource($order),
                'paid' => true,
                'state' => 'paid',
                'message' => '订单已支付',
            ], '订单已支付');
        }
        if ($order->status !== 'pending') {
            return $this->fail('订单已关闭或已取消，请重新下单', 422);
        }
        if ($order->expired_at && now()->greaterThan($order->expired_at)) {
            $order->update(['status' => 'cancelled']);

            return $this->fail('订单已超时，请重新下单', 422);
        }
        $channel = $order->payment_channel_id ? PaymentChannel::find($order->payment_channel_id) : null;
        if (! $channel || $channel->driver !== UsdtPaymentService::DRIVER) {
            return $this->fail('订单支付渠道无效，请重新下单', 422);
        }

        $lockKey = 'usdt:tx:'.$txid;
        if (! Cache::add($lockKey, 1, 30)) {
            return $this->fail('该交易正在验证中，请稍后重试', 409);
        }

        try {
            try {
                $result = $usdt->verify($order, $channel, $txid);
            } catch (RuntimeException $e) {
                return $this->fail($e->getMessage(), 422);
            }

            if ($result['state'] === 'pending') {
                $meta = array_merge(is_array($order->meta) ? $order->meta : [], [
                    'txid' => $txid,
                    'submitted_at' => now()->toISOString(),
                    'last_checked_at' => now()->toISOString(),
                ]);
                $order->update(['meta' => $meta]);
                Payment::updateOrCreate(
                    ['order_id' => $order->id],
                    [
                        'channel_id' => $channel->id,
                        'external_id' => $txid,
                        'amount' => $order->amount,
                        'currency' => $order->currency,
                        'status' => 'pending',
                        'raw_payload' => $result['raw'],
                        'paid_at' => null,
                    ],
                );

                return $this->success([
                    'order' => new OrderResource($order->fresh('plan')),
                    'paid' => false,
                    'state' => 'pending',
                    'confirmations' => $result['confirmations'],
                    'required_confirmations' => $result['required_confirmations'],
                    'message' => sprintf('交易已上链，等待区块确认（%d / %d）', $result['confirmations'], $result['required_confirmations']),
                ], '等待区块确认');
            }

            try {
                $paidOrder = $orders->fulfill($order, $wallet, $txid, array_merge($result['raw'], [
                    'paid_amount' => $result['paid_amount'],
                ]));
            } catch (RuntimeException $e) {
                return $this->fail($e->getMessage(), 422);
            }
            $meta = array_merge(is_array($paidOrder->meta) ? $paidOrder->meta : [], [
                'txid' => $txid,
                'paid_usdt' => $result['paid_amount'],
                'confirmations' => $result['confirmations'],
                'verified_at' => now()->toISOString(),
            ]);
            $paidOrder->forceFill(['meta' => $meta])->save();

            return $this->success([
                'order' => new OrderResource($paidOrder->fresh('plan')),
                'paid' => true,
                'state' => 'paid',
                'confirmations' => $result['confirmations'],
                'required_confirmations' => $result['required_confirmations'],
                'message' => '支付成功，会员与钻石权益已到账',
            ], '支付成功');
        } finally {
            Cache::forget($lockKey);
        }
    }
}
