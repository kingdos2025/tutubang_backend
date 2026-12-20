<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\PaymentChannel;
use App\Services\UsdtPaymentService;
use Illuminate\Validation\ValidationException;

class PaymentChannelController extends AdminCrudController
{
    protected string $model = PaymentChannel::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'payment_channels';

    protected array $filters = ['driver', 'enabled', 'sandbox'];

    protected array $searchable = ['name', 'code'];

    public function __construct()
    {
        $rules = [
            'code' => 'required|string|max:64',
            'name' => 'required|string|max:191',
            'driver' => 'nullable|in:stripe,alipay,wechat,paypal,manual,usdt_trc20',
            'config' => 'nullable|array',
            'currencies' => 'nullable|array',
            'enabled' => 'nullable|boolean',
            'sandbox' => 'nullable|boolean',
            'priority' => 'nullable|integer',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }

    protected function validated(string $action): array
    {
        $data = parent::validated($action);
        $incomingDriver = $data['driver'] ?? null;
        $existing = $action === 'update'
            ? PaymentChannel::query()->find(request()->route('payment_channel'))
            : null;
        $effectiveDriver = $incomingDriver ?? ($existing ? $existing->driver : null);

        if ($incomingDriver === UsdtPaymentService::DRIVER && ! array_key_exists('config', $data) && $action === 'store') {
            throw ValidationException::withMessages(['config' => ['USDT (TRC-20) 渠道必须填写收款地址 wallet_address']]);
        }

        if (array_key_exists('config', $data)) {
            $config = is_array($data['config']) ? $data['config'] : [];
            if ($effectiveDriver === UsdtPaymentService::DRIVER) {
                $validated = validator($config, [
                    'wallet_address' => 'required|string|regex:/^T[1-9A-HJ-NP-Za-km-z]{33}$/',
                    'rate' => 'nullable|numeric|min:0.0001|max:1000000',
                    'confirmations' => 'nullable|integer|min:1|max:100',
                    'contract' => 'nullable|string|max:128',
                    'network' => 'nullable|string|max:32',
                    'api_base' => 'nullable|url|max:191',
                    'api_key' => 'nullable|string|max:255',
                ], [
                    'wallet_address.required' => 'USDT (TRC-20) 渠道必须填写收款地址 wallet_address',
                    'wallet_address.regex' => 'USDT 收款地址格式不正确（TRON 地址以 T 开头，共 34 位）',
                ])->validate();
                try {
                    app(UsdtPaymentService::class)->addressToHex((string) $validated['wallet_address']);
                } catch (\Throwable $e) {
                    throw ValidationException::withMessages(['config' => ['USDT 收款地址校验失败：'.$e->getMessage()]]);
                }
                $config = array_merge([
                    'network' => 'TRC20',
                    'rate' => 1,
                    'confirmations' => 19,
                    'contract' => UsdtPaymentService::DEFAULT_CONTRACT,
                ], $validated);
                // 保留对外统一驱动名所需的路由标记
                $config['gateway'] = UsdtPaymentService::DRIVER;
                unset($config['api_key']);
                if (! empty($validated['api_key'])) {
                    $config['api_key'] = $validated['api_key'];
                }
            } elseif (($config['gateway'] ?? null) === UsdtPaymentService::DRIVER) {
                // 管理员显式切回普通手动渠道时移除 USDT 标记
                unset($config['gateway']);
            }
            $data['config_encrypted'] = $config;
            unset($data['config']);
        } elseif ($incomingDriver === UsdtPaymentService::DRIVER) {
            // 编辑已有 USDT 渠道且未改配置：确保保留 gateway 标记
            $existingConfig = $existing && is_array($existing->config_encrypted) ? $existing->config_encrypted : [];
            if ($existingConfig !== []) {
                $existingConfig['gateway'] = UsdtPaymentService::DRIVER;
                $data['config_encrypted'] = $existingConfig;
            }
        } elseif ($incomingDriver === 'manual' && $existing && is_array($existing->config_encrypted) && ($existing->config_encrypted['gateway'] ?? null) === UsdtPaymentService::DRIVER) {
            // 编辑已有 USDT 渠道并改为普通手动渠道（未传 config）：移除标记
            $existingConfig = $existing->config_encrypted;
            unset($existingConfig['gateway']);
            $data['config_encrypted'] = $existingConfig;
        }

        // 生产数据库 driver 列为历史枚举，不含 usdt_trc20：以 manual + config.gateway 持久化，
        // 模型访问器会把它还原为 usdt_trc20 返回给后台与用户侧逻辑。
        if ($incomingDriver === UsdtPaymentService::DRIVER) {
            $data['driver'] = 'manual';
        }

        return $data;
    }
}
