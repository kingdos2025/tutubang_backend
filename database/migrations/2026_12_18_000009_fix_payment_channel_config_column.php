<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * payment_channels.config_encrypted 以 Laravel encrypted cast 保存密文，
     * 密文是普通字符串而不是合法 JSON，MySQL JSON 列会直接拒绝写入。
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `payment_channels` MODIFY COLUMN `config_encrypted` LONGTEXT NULL');
        }
    }

    public function down(): void
    {
        // 已写入的密文不能安全转换回 JSON 列，保留 LONGTEXT，避免回滚时丢数据。
    }
};
