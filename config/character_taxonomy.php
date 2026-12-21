<?php

/**
 * 角色卡平台分类字典（与自由标签 tags_raw / character_tag 分离）。
 *
 * 修改词表时提升 version；已有卡片的 AI 标注可用
 * scripts/classify-character-taxonomy.mjs --force 重新分类。
 */
return [
    'version' => '2026-12-21-v1',

    // 一张卡最多选择 3 个平台分类：形式必选 1 个，其余分类最多再选 2 个
    'max_terms' => 3,

    'categories' => [
        'form' => [
            'label' => '形式',
            'required' => true,
            'multiple' => false,
            'description' => '卡片的主要交互形式，必选且仅选 1 个',
        ],
        'world' => [
            'label' => '世界',
            'required' => false,
            'multiple' => true,
            'description' => '故事所处的时代、世界观或主要场景',
        ],
        'relationship' => [
            'label' => '关系',
            'required' => false,
            'multiple' => true,
            'description' => '用户与角色之间的核心情感 / 关系模式',
        ],
        'tone' => [
            'label' => '调性',
            'required' => false,
            'multiple' => true,
            'description' => '整体游玩调性与成长机制',
        ],
        'mark' => [
            'label' => '标记',
            'required' => false,
            'multiple' => true,
            'description' => '创作来源与目标受众标记',
        ],
    ],

    'terms' => [
        // 形式
        ['category' => 'form', 'slug' => 'novel', 'name' => '小说', 'sort_order' => 10,
            'criteria' => '以连续的章节 / 长篇剧情阅读为主，用户主要跟随故事推进，自由互动或分支选择较少。'],
        ['category' => 'form', 'slug' => 'solo', 'name' => '单聊', 'sort_order' => 20,
            'criteria' => '以用户与单个角色一对一对话为核心，场景集中在两人互动。'],
        ['category' => 'form', 'slug' => 'ensemble', 'name' => '群像', 'sort_order' => 30,
            'criteria' => '多个角色同时在场或轮流登场，强调群聊、多角色关系与互动。'],
        ['category' => 'form', 'slug' => 'open_world', 'name' => '大世界', 'sort_order' => 40,
            'criteria' => '以开放世界探索、多地点 / 势力 / 事件与宏大世界观为核心，用户可自由移动或触发探索。'],
        ['category' => 'form', 'slug' => 'simulator', 'name' => '模拟器', 'sort_order' => 50,
            'criteria' => '以规则、数值、经营、生存或系统面板等模拟玩法为核心，例如 RPG 系统、沙盒模拟、人生模拟或策略经营。'],

        // 世界
        ['category' => 'world', 'slug' => 'urban', 'name' => '都市', 'sort_order' => 10,
            'criteria' => '现代城市、当代日常或近现实都市生活。'],
        ['category' => 'world', 'slug' => 'workplace', 'name' => '职场', 'sort_order' => 20,
            'criteria' => '公司、办公室、职业关系或职场事务是主要场景 / 剧情推动力。'],
        ['category' => 'world', 'slug' => 'campus', 'name' => '校园', 'sort_order' => 30,
            'criteria' => '学校、大学、教室、社团或学生时代的校园生活。'],
        ['category' => 'world', 'slug' => 'ancient', 'name' => '古风', 'sort_order' => 40,
            'criteria' => '中国古代或东方古典背景，包括古言、武侠、仙侠、宫廷等。'],
        ['category' => 'world', 'slug' => 'fantasy', 'name' => '奇幻', 'sort_order' => 50,
            'criteria' => '魔法、异族、神话、超自然或架空奇幻世界。'],
        ['category' => 'world', 'slug' => 'time_travel', 'name' => '穿越', 'sort_order' => 60,
            'criteria' => '穿越、转生、重生、异世界传送或跨越时代 / 世界的设定。'],
        ['category' => 'world', 'slug' => 'apocalypse', 'name' => '末世', 'sort_order' => 70,
            'criteria' => '末日、废土、丧尸、灾变、资源匮乏或文明崩塌后的世界。'],
        ['category' => 'world', 'slug' => 'sci_fi', 'name' => '科幻', 'sort_order' => 80,
            'criteria' => '未来科技、太空、机器人 / AI、赛博朋克或硬科幻设定。'],
        ['category' => 'world', 'slug' => 'mystery', 'name' => '悬疑', 'sort_order' => 90,
            'criteria' => '推理、凶案、惊悚、密室、秘密调查或强悬疑叙事。'],

        // 关系
        ['category' => 'relationship', 'slug' => 'family', 'name' => '家庭', 'sort_order' => 10,
            'criteria' => '核心关系是家人、亲子、继亲、兄弟姐妹或家庭同居日常。'],
        ['category' => 'relationship', 'slug' => 'pure_love', 'name' => '纯爱', 'sort_order' => 20,
            'criteria' => '专一、真挚、浪漫的恋爱或情感主线，不以出轨 / NTR 为卖点。'],
        ['category' => 'relationship', 'slug' => 'discipline', 'name' => '调教', 'sort_order' => 30,
            'criteria' => '包含明确的支配与服从、主从、训练或成人向权力关系。'],
        ['category' => 'relationship', 'slug' => 'harem', 'name' => '后宫', 'sort_order' => 40,
            'criteria' => '多位角色围绕主角展开恋爱 / 亲密关系，或明确的多伴侣设定。'],
        ['category' => 'relationship', 'slug' => 'love_rivals', 'name' => '修罗场', 'sort_order' => 50,
            'criteria' => '多角情感冲突、争风吃醋、情敌对峙或多人之间的高张力关系。'],
        ['category' => 'relationship', 'slug' => 'ntr', 'name' => 'NTR', 'sort_order' => 60,
            'criteria' => '以伴侣被夺、出轨、绿帽或背叛为核心情节 / 明确卖点。'],

        // 调性
        ['category' => 'tone', 'slug' => 'development', 'name' => '养成', 'sort_order' => 10,
            'criteria' => '强调培养角色、逐步成长、关系慢慢升温或数值 / 能力养成。'],
        ['category' => 'tone', 'slug' => 'comedy', 'name' => '搞笑', 'sort_order' => 20,
            'criteria' => '整体轻松幽默、荒诞喜剧或搞笑吐槽向。'],

        // 标记
        ['category' => 'mark', 'slug' => 'fanwork', 'name' => '同人', 'sort_order' => 10,
            'criteria' => '基于已有动漫、游戏、影视、小说等 IP 或现实人物 / 团体进行二创。'],
        ['category' => 'mark', 'slug' => 'female_oriented', 'name' => '女性向', 'sort_order' => 20,
            'criteria' => '明确面向女性受众，例如乙女、逆后宫、男性角色恋爱向或女性主视角情感向。'],
    ],

    'classification' => [
        'timeout_seconds' => 150,
        'temperature' => 0.1,
        // M3.1-Flash 为思考模型，max_tokens 同时约束思考 + 最终 JSON；预留足够思考预算避免 length
        'max_tokens' => 4096,
        'description_chars' => 1800,
        'play_guide_chars' => 900,
        'first_mes_chars' => 700,
        'scenario_chars' => 400,
        'personality_chars' => 400,
    ],
];
