<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PaymentChannel extends Model
{
    use BelongsToTenant;

    protected $table = 'payment_channels';

    protected $guarded = [];

    protected $casts = [
        'config_encrypted' => 'encrypted:array',
        'currencies' => 'array',
        'enabled' => 'bool',
        'sandbox' => 'bool',
    ];

    /**
     * 数据库 driver 列是历史枚举（stripe/alipay/wechat/paypal/manual），
     * 为免在生产环境执行 ALTER TABLE，USDT (TRC-20) 渠道在库里以 driver=manual
     * + config.gateway=usdt_trc20 存储；读取时对外仍呈现为 usdt_trc20，
     * 因此后台下拉、用户侧校验和订单消费方看到的都是统一驱动名。
     */
    public function getDriverAttribute($value)
    {
        if ($value === 'usdt_trc20') {
            return $value;
        }
        if ($value === 'manual') {
            try {
                $config = $this->config_encrypted;
                if (is_array($config) && ($config['gateway'] ?? null) === 'usdt_trc20') {
                    return 'usdt_trc20';
                }
            } catch (\Throwable $e) {
                return $value;
            }
        }

        return $value;
    }
}
