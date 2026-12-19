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
        if (array_key_exists('config', $data)) {
            $config = is_array($data['config']) ? $data['config'] : [];
            $driver = $data['driver'] ?? null;
            if ($driver === null && $action === 'update') {
                $driver = $this->query()->find(request()->route('payment_channel'))?->driver;
            }
            if ($driver === UsdtPaymentService::DRIVER) {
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
            }
            $data['config_encrypted'] = $config;
            unset($data['config']);
        }

        return $data;
    }
}
