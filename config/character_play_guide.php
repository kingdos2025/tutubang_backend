<?php

/**
 * AI 游玩攻略生成配置。
 *
 * 攻略来自角色卡公开设定（简介 / 性格 / 场景 / 开场白等），写入 characters.play_guide，
 * 展示在发现页角色卡与对话页「游玩攻略」，不改变角色提示词字段。
 */
return [
    'version' => '2026-12-21-v1',
    'timeout_seconds' => 180,
    'temperature' => 0.4,
    // 思考模型的思维链 + 正文共享该预算；游玩攻略正文约 450–850 汉字
    'max_tokens' => 8192,
    'min_chars' => 120,
    'max_chars' => 3000,
    'input' => [
        'description_chars' => 2600,
        'personality_chars' => 500,
        'scenario_chars' => 600,
        'first_mes_chars' => 900,
        'mes_example_chars' => 500,
        'play_guide_chars' => 900,
        'taxonomy_limit' => 3,
    ],
];
