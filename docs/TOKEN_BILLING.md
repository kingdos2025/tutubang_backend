# AI 用量计费与钱包批次

## 口径

- 后台「模型计费」直接填写**用户最终收费单价**，系统不再自动乘倍率。
  - 对话 / 翻译：`input_price`、`output_price`（USD / 1M tokens）；缓存命中、缓存写入可选，留空按输入价。
  - 生图：`unit_price` 为每张图片 USD。
  - TTS：`unit_price` 为每 1,000 字符 USD。
- `US$1 = 10,000 点`；`1 点 = 1 金币 = 1 钻石`的消费购买力。
- 最终点数 = `ceil(原始点数 / 100) × 100`，最低 100 点；每次调用只取整一次。
- 原始点数：
  - token：`(未缓存输入 × 输入价 + 缓存读 token × 缓存读价 + 缓存写 token × 缓存写价 + 输出 token × 输出价) / 1,000,000 × 10,000`
  - 生图：`张数 × 每张收费价 × 10,000`
  - TTS：`字符数 / 1,000 × 每千字符收费价 × 10,000`
- 扣款顺序：**先扣金币**（30 天有效批次，最早到期 FEFO），不足再扣钻石。
- 钻石只能通过充值产生且不过期；金币通过任务、活动、后台调整等产生，每次发放独立 30 天有效。新入账与调整金额必须为 100 的倍数。

## 数据结构

- `ai_model_prices`：模型最终收费价配置（`model_type + model` 唯一）。
- `ai_billing_records`：每次 AI 调用的预授权与结算审计（真实/估算用量、价格快照、扣点、金币/钻石拆分、实收 USD 等）。
- `coin_lots`：金币批次（`granted_amount`、`remaining_amount`、`locked_amount`、`expires_at`、`status`、幂等键）。
- `wallet_transactions.idempotency_key`：钱包流水幂等键。

迁移：

- `2026_12_20_220000_create_ai_billing_tables.php`
- `2026_12_20_220100_migrate_coins_to_lots.php`
  - 历史钻石/金币余额规范为 100 的倍数（零头向上补足）。
  - 历史金币转为一条期初批次，到期时间为迁移时间 + 30 天。

## 预授权 → 结算

- 调用前根据输入估算与 `max_tokens` 计算预授权点数，在一个事务中按 FEFO 冻结金币批次，不足部分冻结钻石；余额不足直接拒绝，不调用上游。
- 成功返回后按上游真实 usage 结算：扣减已冻结的金币/钻石并释放多余冻结，多冻结部分退回。实际点数超过预授权时尝试从剩余可用余额补扣，仍不足记入 `uncovered_points` 审计。
- 上游失败 / 取消且无输出：释放全部冻结；部分输出或流式取消：按真实 usage（缺失时按估算并标记 `estimated`）结算。
- 对话与重新生成：OpenAI 兼容 SSE 请求带 `stream_options.include_usage=true`，读取最终 usage 块；无 usage 时使用保守估算。
- 翻译、配图、配语音（消息级创作与直接生成接口）均接入同一预授权 / 结算流程。
- 预授权超时时间默认 10 分钟，超时可由 `billing:maintenance` 释放。

## 后台与命令

- 管理台 `/admin/sillytavern-tool/model-prices`「模型计费」：维护价格、启停计费；未配置启用价格的模型会被服务端拦截并提示管理员配置。
- 管理台 `/admin/sillytavern-tool/billing-records`「计费记录」：只读查看预授权/结算审计。
- 用户端钱包接口 `GET /wallet` 返回可用余额、最早金币到期时间与金币批次摘要。
- `php artisan billing:maintenance`：释放超时预授权、核销到期金币；建议由定时任务定期执行（钱包查询/入账/调用前也会惰性核销）。

## 上线注意

部署后必须在后台「模型计费」为实际使用的模型填写启用价格，否则调用会被 503 拦截。当前线上对话连接默认模型 `MiniMax-M3.1-Flash`；生图 `image-01` / `image-01-live`；TTS `speech-2.8-hd` 等模型名需与连接实际使用的模型名完全一致（区分大小写）。
