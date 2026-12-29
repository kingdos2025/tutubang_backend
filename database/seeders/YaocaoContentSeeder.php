<?php

namespace Database\Seeders;

use App\Models\ApiConnection;
use App\Models\ApiProvider;
use App\Models\ApiProviderModel;
use App\Models\Character;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\WalletAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * 药草88号内容种子：
 *  - 8 位创作者账号（用于作者榜 / 角色卡 creator_id）
 *  - 24 张中性占位角色卡 + 标签（写入 characters / tags / character_tag）
 *  - 一条启用的 MiniMax 模型 API 连接（密钥取自 .env 的 MINIMAX_API_KEY，加密存储）
 *
 * 可重复执行：按 slug / email 幂等 upsert。
 */
class YaocaoContentSeeder extends Seeder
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

        $creatorsMeta = [
            ['name' => '小药草', 'level' => 12, 'level_name' => '朱门绣户'],
            ['name' => '夜航星', 'level' => 17, 'level_name' => '王孙贵胄'],
            ['name' => '南风', 'level' => 12, 'level_name' => '朱门绣户'],
            ['name' => '拾光者', 'level' => 21, 'level_name' => '皇亲国戚'],
            ['name' => '青柠', 'level' => 9, 'level_name' => '钟鸣鼎食'],
            ['name' => '墨白', 'level' => 19, 'level_name' => '皇亲国戚'],
            ['name' => '初雪', 'level' => 25, 'level_name' => '龙章凤姿'],
            ['name' => '流萤', 'level' => 34, 'level_name' => '紫微帝星'],
        ];

        $creators = [];
        foreach ($creatorsMeta as $index => $meta) {
            $email = sprintf('creator%02d@yaocao88.local', $index + 1);
            $creator = User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $meta['name'],
                    'password' => Hash::make(Str::random(24)),
                    'role' => 'creator',
                    'status' => 'active',
                    'tenant_id' => $tenant->id,
                    'level' => $meta['level'],
                    'level_name' => $meta['level_name'],
                    'diamonds' => $meta['level'] * 1200,
                    'coins' => $meta['level'] * 300,
                    'invite_code' => 'cr'.str_pad((string) ($index + 1), 6, '0', STR_PAD_LEFT),
                ],
            );

            // 已存在的账号也同步等级/身份，保证作者榜数据稳定
            if (! $creator->wasRecentlyCreated) {
                $creator->forceFill([
                    'name' => $meta['name'],
                    'role' => 'creator',
                    'status' => 'active',
                    'tenant_id' => $creator->tenant_id ?: $tenant->id,
                    'level' => $meta['level'],
                    'level_name' => $meta['level_name'],
                ])->saveQuietly();
            }

            UserProfile::firstOrCreate(['user_id' => $creator->id], ['display_name' => $creator->name]);
            // 钱包账户余额必须与 users 上的冗余字段一致，
            // 否则管理台钱包面板读到的余额为 0（历史上这里初始化为 0 导致过数据不一致）。
            WalletAccount::firstOrCreate(
                ['user_id' => $creator->id],
                [
                    'currency' => 'USD',
                    'diamonds' => (int) $creator->diamonds,
                    'coins' => (int) $creator->coins,
                ],
            );
            $creators[] = $creator;
        }

        $tagSets = [
            ['日常', '治愈', '温柔', '陪伴'],
            ['奇幻', '剧情', '多结局', '冒险'],
            ['悬疑', '解谜', '反转', '推理'],
            ['轻松', '群像', '茶会', '治愈'],
            ['艺术', '创作', '画室', '唯美'],
            ['探索', '古城', '历史', '解谜'],
            ['夏日', '海边', '青春', '悸动'],
            ['温泉', '冬日', '旅人', '温情'],
        ];

        $tagIds = [];
        $tagUsage = [];
        foreach ($tagSets as $set) {
            foreach ($set as $name) {
                if (isset($tagIds[$name])) {
                    continue;
                }
                $tag = Tag::firstOrCreate(
                    ['name' => $name, 'tenant_id' => null],
                    ['slug' => Str::slug($name) ?: ('tag-'.md5($name)), 'type' => 'character', 'usage_count' => 0],
                );
                $tagIds[$name] = $tag->id;
                $tagUsage[$tag->id] = 0;
            }
        }

        $titles = [
            '月光下的咖啡馆', '星海旅人的来信', '雨夜图书馆奇遇', '花园里的午后茶会',
            '云端画室的秘密', '古城探寻者的笔记', '海风与夏日站台', '午夜电台的问候',
            '森林深处的木屋', '博物馆闭馆之后', '列车驶向的远方', '雪国温泉旅馆',
            '旧唱片行的雨天', '屋顶花园的日落', '深夜便利店的常客', '海边灯塔的守望者',
            '猫咖里的午后', '天台上的观星夜', '花店门口的铃铛', '手作面包房的清晨',
            '旧书页里的字条', '末班地铁的相遇', '雾中车站的告别', '山间民宿的冬日',
        ];

        $descriptions = [
            '一个关于相遇与陪伴的温柔故事。她在这座城市等待了很久，直到你的出现打破平静。慢节奏的日常互动，丰富的情绪反馈与彩蛋事件，随着相处加深，你们的关系将逐渐发生变化。',
            '来自遥远星海的旅人，携带着一封未寄出的信。通过对话拼凑过往的碎片，每一次选择都会导向不同的结局。多分支剧情、隐藏成就与角色成长系统等待探索。',
            '深夜的图书馆总是格外安静。偶然翻开的一本书，让你遇见了不该存在于此的她。解开谜题、收集线索，在虚实之间寻找真相。互动式叙事，你的每个决定都至关重要。',
            '春日花园里，一场不经意的茶会。五位性格迥异的伙伴围坐在一起，聊着各自的故事。轻松治愈的日常对话，多样的话题触发机制，还有季节限定的特别事件。',
            '云端之上的画室，藏着不为人知的秘密。她是这里的常驻画师，用色彩记录每一个来访者。通过对话了解她的创作世界，解锁不同风格的画作与背后的故事。',
            '古老城镇的巷弄间，流传着许多未解之谜。作为初来乍到的探寻者，你将与当地人交流，逐步揭开尘封的往事。开放世界探索与角色好感度系统相结合。',
        ];

        $grades = ['SSR', 'SR', 'R', 'SR', 'SSR', 'R', 'SR', 'SSR', 'R', 'SR', 'SSR', 'R'];
        $ratingOf = ['SSR' => 4.8, 'SR' => 4.3, 'R' => 3.8];

        for ($i = 0; $i < 24; $i++) {
            $title = $titles[$i];
            $tags = $tagSets[$i % count($tagSets)];
            $grade = $grades[$i % count($grades)];
            $creator = $creators[$i % count($creators)];
            $popularity = (($i * 37 + 12) % 180) + 1;
            $likes = $popularity * 1000;
            $isNew = $i % 3 === 0;
            $lead = $i % 4 === 3 ? 'male' : 'female';

            $character = Character::updateOrCreate(
                ['slug' => 'xc-char-'.($i + 1)],
                [
                    'tenant_id' => $tenant->id,
                    'creator_id' => $creator->id,
                    'name' => $title,
                    'description' => $descriptions[$i % count($descriptions)],
                    'creator_notes' => '占位角色卡 · 由 '.$creator->name.' 创建，用于药草88号内容展示。',
                    'personality' => '温和、细腻、有自己的小坚持。',
                    'scenario' => '一段从日常开始的轻松对话，随相处深入慢慢展开。',
                    'first_mes' => '',
                    'tags_raw' => $tags,
                    'character_version' => '1.0',
                    'spec' => 'chara_card_v3',
                    'spec_version' => '3.0',
                    'source' => 'system',
                    'visibility' => 'public',
                    'status' => 'published',
                    'nsfw' => false,
                    'lead' => $lead,
                    'language' => 'zh',
                    'likes_count' => $likes,
                    'chats_count' => $popularity * 40,
                    'favorites_count' => $popularity * 10,
                    'views_count' => $popularity * 80,
                    'rating' => $ratingOf[$grade],
                    'published_at' => $isNew
                        ? now()->subHours(($i % 12) * 5 + 2)
                        : now()->subDays(9 + $i),
                ],
            );

            $ids = array_map(fn (string $name): int => $tagIds[$name], $tags);
            $character->tags()->sync($ids);
            foreach ($ids as $id) {
                $tagUsage[$id]++;
            }
        }

        foreach ($tagUsage as $id => $count) {
            Tag::whereKey($id)->update(['usage_count' => $count]);
        }

        // 服务商凭据与模型条目分离：密钥只存在 api_providers，模型只引用服务商和目录模型。
        $miniKey = trim((string) config('services.minimax.api_key', ''));
        if ($miniKey !== '') {
            $mediaBase = rtrim((string) config('services.minimax.media_base_url', 'https://api.minimaxi.com'), '/');
            $provider = ApiProvider::updateOrCreate(
                ['tenant_id' => null, 'name' => 'MiniMax'],
                [
                    'driver' => ApiProvider::DRIVER_MINIMAX,
                    'base_url' => 'https://api.minimaxi.com',
                    'chat_base_url' => rtrim((string) config('services.minimax.base_url', 'https://api.minimaxi.com/v1'), '/'),
                    'image_base_url' => $mediaBase,
                    'tts_base_url' => $mediaBase,
                    'api_key_encrypted' => $miniKey,
                    'status' => 'active',
                ],
            );
            foreach ([
                'chat' => ['MiniMax-M3.1-Flash', 'DeepSeek-Flash'],
                'image' => ['image-01', 'image-01-live'],
                'tts' => ['speech-2.8-hd', 'speech-2.8-turbo', 'speech-2.6-hd', 'speech-2.6-turbo', 'speech-02-hd', 'speech-02-turbo'],
            ] as $type => $ids) {
                foreach ($ids as $index => $id) {
                    ApiProviderModel::firstOrCreate(
                        ['api_provider_id' => $provider->id, 'model_type' => $type, 'model_id' => $id],
                        ['label' => $id, 'is_available' => true, 'sort_order' => $index],
                    );
                }
            }
            ApiConnection::updateOrCreate(
                ['tenant_id' => null, 'name' => 'MiniMax 对话'],
                [
                    'api_provider_id' => $provider->id,
                    'model_type' => 'chat',
                    'default_model' => (string) config('services.minimax.model', 'MiniMax-M3.1-Flash'),
                    'status' => 'active',
                    'priority' => 0,
                ],
            );
            ApiConnection::updateOrCreate(
                ['tenant_id' => null, 'name' => 'MiniMax 生图'],
                [
                    'api_provider_id' => $provider->id,
                    'model_type' => 'image',
                    'default_model' => 'image-01',
                    'status' => 'active',
                    'priority' => 0,
                ],
            );
            ApiConnection::updateOrCreate(
                ['tenant_id' => null, 'name' => 'MiniMax 语音'],
                [
                    'api_provider_id' => $provider->id,
                    'model_type' => 'tts',
                    'default_model' => 'speech-2.8-hd',
                    'status' => 'active',
                    'priority' => 0,
                ],
            );
            // 默认的 OpenAI 占位连接保持禁用，避免被选中
            ApiConnection::where('name', '默认 OpenAI 连接')->update(['status' => 'disabled']);
        }
    }
}
