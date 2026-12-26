<?php

return [
    // 验证码有效期（分钟）与重发冷却（秒）
    'code_ttl_minutes' => (int) env('REGISTRATION_CODE_TTL_MINUTES', 10),
    'resend_cooldown_seconds' => (int) env('REGISTRATION_CODE_RESEND_SECONDS', 60),

    // 同一个验证码最多可输错的次数，达到后必须重新获取
    'max_attempts' => 5,

    // 防刷：同一邮箱每天最多发送次数、同一 IP 每小时最多发送次数
    'max_sends_per_email_per_day' => 10,
    'max_sends_per_ip_per_hour' => 20,

    // 仅本地联调/自动化测试使用：允许在 MAIL_MAILER=log 时也生成验证码并写入日志。
    // 生产环境保持 false，避免“接口成功但用户收不到邮件”。
    'allow_log_mailer' => filter_var(env('REGISTRATION_ALLOW_LOG_MAILER', false), FILTER_VALIDATE_BOOLEAN),
];
