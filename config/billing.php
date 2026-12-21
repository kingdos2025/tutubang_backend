<?php

return [
    // 1 USD = 10,000 点；1 点 = 1 金币 = 1 钻石的消费购买力。
    'points_per_usd' => 10000,

    // 每次扣费向上取整到 100 的倍数，最低 100 点。
    'point_step' => 100,

    // 金币每次发放独立 30 天有效。
    'coin_expire_days' => 30,

    // 预授权超时自动释放时间。
    'hold_ttl_minutes' => 10,

    // 对话输出 token 上限（用于把预授权控制在可预测范围）。
    'max_output_tokens' => 4096,
    'default_max_output_tokens' => 1024,
    'translation_max_output_tokens' => 4096,
    // 提示词编译同样可能由思考模型执行：max_tokens 同时约束思考 + JSON 输出，预留 4096 防止空内容。
    'image_prompt_max_tokens' => 4096,

    // 对话模型请求总时限（秒）；超时中断按输入 token + 500 积分计费。
    'chat_timeout_seconds' => 180,
    'timeout_penalty_points' => 500,
];
