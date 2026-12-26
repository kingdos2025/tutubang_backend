<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | 对话模型上游（MiniMax Open Platform，OpenAI 兼容 /v1/chat/completions）
    | 后台配置的密钥只存在服务端 api_providers 的加密列（或 .env 兜底），绝不下发前端。
    */
    'minimax' => [
        'api_key' => env('MINIMAX_API_KEY'),
        'base_url' => env('MINIMAX_BASE_URL', 'https://api.minimaxi.com/v1'),
        'model' => env('MINIMAX_MODEL', 'MiniMax-M3.1-Flash'),
        // 多模态（图像 image-01 / 语音 speech-2.8-hd）国内站域名。
        // 实测本机 PHP cURL 对 api.minimax.cn 缺中间证书（cURL error 60），api.minimaxi.com 证书链完整且同一把 key 可用。
        'media_base_url' => env('MINIMAX_MEDIA_BASE_URL', 'https://api.minimaxi.com'),
    ],

    /*
    | TRON / TronGrid：USDT (TRC-20) 链上支付校验使用。
    | api_key 可选（公共接口有速率限制）；也可在支付渠道 config 里单独配置 api_base / api_key。
    */
    'trongrid' => [
        'base_url' => env('TRONGRID_BASE_URL', 'https://api.trongrid.io'),
        'api_key' => env('TRONGRID_API_KEY', ''),
    ],

    // TronGrid 限流（429）或不可用时的备用链上数据源，无需密钥。
    'tronscan' => [
        'base_url' => env('TRONSCAN_BASE_URL', 'https://apilist.tronscanapi.com'),
    ],

];
