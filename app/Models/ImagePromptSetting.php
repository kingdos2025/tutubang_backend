<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * 生图提示词编译模型来源配置（平台全局一条，租户可覆盖）。
 */
class ImagePromptSetting extends Model
{
    use BelongsToTenant;

    protected $table = 'image_prompt_settings';

    protected $guarded = [];

    protected $casts = [
        'follow_chat_model' => 'bool',
        'api_connection_id' => 'integer',
    ];

    public function connection()
    {
        return $this->belongsTo(ApiConnection::class, 'api_connection_id');
    }

    /**
     * 某会话租户实际生效的配置：租户自己的记录优先，否则回退平台全局记录。
     * 尚未保存过配置时返回内存中的默认值（跟随当前对话模型）。
     */
    public static function effectiveFor(?int $tenantId): self
    {
        if ($tenantId !== null) {
            $own = static::query()->where('tenant_id', $tenantId)->first();
            if ($own) {
                return $own;
            }
        }

        $global = static::query()->whereNull('tenant_id')->first();
        if ($global) {
            return $global;
        }

        return new static([
            'tenant_id' => null,
            'follow_chat_model' => true,
            'model' => (string) config('billing.image_prompt_model', 'deepseek-v4.1-flash'),
        ]);
    }
}
