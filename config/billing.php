<?php

return [
    // 1 USD = 10,000 点；1 点 = 1 金币 = 1 钻石的消费购买力。
    'points_per_usd' => 10000,

    // 每次扣费按 100 积分向上取整，最低 100 积分（旧记录仍按各自 pricing_snapshot 结算）。
    'point_step' => 100,
    'minimum_points' => 100,

    // 对话 / 翻译 token 计费：加权用量（tokens × USD / 1M 单价）/ 5 = 原始积分。
    // 例：3446×0.30 + 470×1.20 = 1597.8；1597.8 / 5 = 319.56 原始积分 → 向上取整到 100 的倍数 = 400 积分。
    // 1 积分仍为 US$0.0001（1 USD = 10,000 积分）；存放在 pricing_snapshot 以兼容历史冻结记录。
    'token_points_divisor' => 5,

    // 尾部余额不足时的小额透支额度（积分）；有欠款时暂停 AI 调用，充值/奖励到账自动抵扣。
    // 500 积分 = US$0.05，小额透支上限（尾部余额不足时使用；充值/奖励到账自动抵扣）。
    'overdraft_limit_points' => 500,

    // 金币每次发放独立 30 天有效。
    'coin_expire_days' => 30,

    // 预授权超时自动释放时间。
    'hold_ttl_minutes' => 10,

    // 对话输出 token 上限（预授权按此上限估算；单次对话可在设置中覆盖，但不会超过此值）。
    'min_output_tokens' => 1024,
    'max_output_tokens' => 655355,
    // 推理模型会先消耗思考 token；默认值需给正文留出空间，否则思考阶段就可能耗尽额度导致空回复。
    'default_max_output_tokens' => 4096,
    'translation_max_output_tokens' => 4096,
    // 提示词编译同样可能由思考模型执行：max_tokens 同时约束思考 + JSON 输出，预留 4096 防止空内容。
    'image_prompt_max_tokens' => 4096,
    // 后台「生图提示词设置」关闭「跟随当前模型」时的默认自定义模型名；实际连接和模型以设置表为准。
    'image_prompt_model' => env('BILLING_IMAGE_PROMPT_MODEL', 'deepseek-v4.1-flash'),

    // 对话模型请求总时限（秒）；超时中断按输入 token + 500 积分计费。
    'chat_timeout_seconds' => 180,
    'timeout_penalty_points' => 500,
];
