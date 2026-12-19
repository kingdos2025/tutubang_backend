<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\Api\V1\GenericResource;
use App\Models\PaymentChannel;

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
            'driver' => 'nullable|in:stripe,alipay,wechat,paypal,manual',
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
            $data['config_encrypted'] = $data['config'];
            unset($data['config']);
        }

        return $data;
    }
}
