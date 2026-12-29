<?php

namespace Database\Seeders;

use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ApiProviderModel;
use App\Models\MembershipPlan;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(
            ['slug' => 'default'],
            ['name' => '药草88号', 'status' => 'active', 'settings' => []],
        );
        if ($tenant->name !== '药草88号') {
            $tenant->forceFill(['name' => '药草88号'])->save();
        }

        $admin = User::firstOrCreate(
            ['email' => 'admin@yaocao88.local'],
            [
                'name' => '平台管理员',
                'password' => Hash::make('Admin@123456'),
                'role' => 'super_admin',
                'status' => 'active',
                'invite_code' => 'admin0001',
            ],
        );

        $user = User::firstOrCreate(
            ['email' => 'user@yaocao88.local'],
            [
                'name' => '普通用户',
                'password' => Hash::make('User@123456'),
                'role' => 'user',
                'status' => 'active',
                'tenant_id' => $tenant->id,
                'level' => 1,
                'level_name' => '初入朱门',
                'invite_code' => 'demo00001',
            ],
        );

        foreach ([$admin, $user] as $account) {
            UserProfile::firstOrCreate(['user_id' => $account->id], ['display_name' => $account->name]);
            WalletAccount::firstOrCreate(['user_id' => $account->id]);
        }

        $plans = [
            ['code' => 'week', 'name' => '周卡会员', 'duration_days' => 7, 'price' => 9.99, 'bonus_diamonds' => 105000, 'total_diamonds' => 119000, 'daily_coins' => 2000, 'bonus_percent' => 19],
            ['code' => 'month', 'name' => '月度会员', 'duration_days' => 30, 'price' => 19.99, 'bonus_diamonds' => 220000, 'total_diamonds' => 280000, 'daily_coins' => 2000, 'bonus_percent' => 40, 'hot' => true],
            ['code' => 'quarter', 'name' => '季度会员', 'duration_days' => 90, 'price' => 49.99, 'bonus_diamonds' => 600000, 'total_diamonds' => 780000, 'daily_coins' => 2000, 'bonus_percent' => 56],
            ['code' => 'half', 'name' => '半年会员', 'duration_days' => 180, 'price' => 99.99, 'bonus_diamonds' => 1300000, 'total_diamonds' => 1660000, 'daily_coins' => 2000, 'bonus_percent' => 66],
        ];
        foreach ($plans as $index => $plan) {
            MembershipPlan::firstOrCreate(
                ['tenant_id' => null, 'code' => $plan['code']],
                $plan + ['currency' => 'USD', 'sort_order' => $index, 'status' => 'active'],
            );
        }

        $tasks = [
            ['code' => 'sign', 'group_name' => '聊天', 'title' => '每日签到', 'trigger_type' => 'sign_in', 'period' => 'daily', 'target_value' => 1, 'reward_amount' => 2000],
            ['code' => 'chat3', 'group_name' => '聊天', 'title' => '和任意角色聊天 · 每日 3 次', 'trigger_type' => 'chat_count', 'period' => 'daily', 'target_value' => 3, 'reward_amount' => 1000],
            ['code' => 'like', 'group_name' => '聊天', 'title' => '给近期角色卡点赞和评论', 'trigger_type' => 'like_card', 'period' => 'daily', 'target_value' => 1, 'reward_amount' => 1000],
            ['code' => 'send30', 'group_name' => '聊天', 'title' => '今日累计发送 30 条聊天消息', 'trigger_type' => 'chat_count', 'period' => 'daily', 'target_value' => 30, 'reward_amount' => 3000, 'vip_only' => true],
            ['code' => 'publish', 'group_name' => '创作', 'title' => '发布 1 张角色卡到官方频道', 'trigger_type' => 'publish_card', 'period' => 'daily', 'target_value' => 1, 'reward_amount' => 2000, 'vip_only' => true],
            ['code' => 'invite', 'group_name' => '社区', 'title' => '每日邀请一位有效用户', 'trigger_type' => 'invite', 'period' => 'daily', 'target_value' => 1, 'reward_amount' => 3000],
            ['code' => 'bot', 'group_name' => '账号设置', 'title' => '开启 Bot 消息通知', 'trigger_type' => 'telegram', 'period' => 'once', 'target_value' => 1, 'reward_amount' => 1000],
        ];
        foreach ($tasks as $index => $task) {
            Task::firstOrCreate(
                ['tenant_id' => null, 'code' => $task['code']],
                $task + ['reward_asset' => 'coins', 'is_active' => true, 'sort_order' => $index],
            );
        }

        $openai = ApiProvider::firstOrCreate(
            ['tenant_id' => null, 'name' => 'OpenAI（默认）'],
            [
                'driver' => ApiProvider::DRIVER_OPENAI,
                'base_url' => 'https://api.openai.com/v1',
                'chat_base_url' => 'https://api.openai.com/v1',
                'status' => 'disabled',
            ],
        );
        ApiProviderModel::firstOrCreate(
            ['api_provider_id' => $openai->id, 'model_type' => 'chat', 'model_id' => 'gpt-4o-mini'],
            ['label' => 'GPT-4o mini', 'is_available' => true, 'sort_order' => 0],
        );
        ApiConnection::firstOrCreate(
            ['tenant_id' => null, 'name' => '默认 OpenAI 连接'],
            [
                'api_provider_id' => $openai->id,
                'model_type' => 'chat',
                'default_model' => 'gpt-4o-mini',
                'status' => 'disabled',
                'priority' => 100,
            ],
        );

        // 药草88号内容种子：创作者 / 24 张角色卡 / 标签 / MiniMax 连接
        $this->call(YaocaoContentSeeder::class);
    }
}
