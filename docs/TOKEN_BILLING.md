# AI 用量计费与钱包批次

## 口径

- 管理员在后台「对话模型管理 / 生图模型管理 / TTS模型管理」的模型连接里直接填写**用户最终收费单价**，系统不再自动乘倍率；保存连接时同步写入结算价格表 `ai_model_prices`。
  - 对话 / 翻译：`input_price`、`output_price`（USD / 1M tokens）；缓存命中、缓存写入可选，留空按输入价。
  - 生图：`unit_price` 为每张图片 USD。
  - TTS：`unit_price` 为每 `unit_seconds` 秒（默认 1 秒）USD；按实际音频时长（毫秒换算秒）结算。
- `US$1 = 10,000 点`；`1 点 = 1 金币 = 1 钻石`的消费购买力。
- 最终点数 = `ceil(原始点数 / 100) × 100`，最低 100 点；每次调用只取整一次。
- 原始点数：
  - token：`(未缓存输入 × 输入价 + 缓存读 token × 缓存读价 + 缓存写 token × 缓存写价 + 输出 token × 输出价) / 1,000,000 × 10,000`
  - 生图：`张数 × 每张收费价 × 10,000`
  - TTS：`音频秒数 / unit_seconds × 每档收费价 × 10,000`
- 扣款顺序：**先扣金币**（30 天有效批次，最早到期 FEFO），不足再扣钻石。
- 钻石只能通过充值产生且不过期；金币通过任务、活动、后台调整等产生，每次发放独立 30 天有效。新入账与调整金额必须为 100 的倍数。
- **对话模型请求总时限 3 分钟（180 秒）**：从发起上游请求开始计时，到 180 秒仍未完整读完响应即中断上游读取；不计正常输出费用，改按 **输入 token 费用 + 500 积分** 结算，再按 100 积分向上取整：
  - `超时扣点 = ceil((输入 token 费用点数 + 500) / 100) × 100`
  - 例：输入 token 原始点数 100 → `100 + 500 = 600` 点；输入原始点数 24.5 → `24.5 + 500 = 524.5` → 扣 600 点
  - 输入 token 优先取已收到的上游 usage；未收到时用发送给模型的 messages 保守估算（按输入收费价，无缓存信息时按未缓存输入价）
  - 已产生的部分正文 / 推理仍保存到消息以便查看，但不计入超时扣点
  - 预授权至少冻结「输入估算费用 + 500 积分」，保证超时扣点可从冻结额度中结算
  - 翻译（同一对话模型）同步使用 180 秒总时限与相同超时计费规则
  - 计费审计记录 `usage_source=timeout`，`error` 写明超时原因；前端对话会收到错误事件并展示

## 数据结构

- `ai_model_prices`：模型最终收费价结算表（`model_type + model` 唯一），由 `api_connections` 上的计费字段在保存时同步（`api_connection_id`、`unit_seconds` 等）。
- `ai_billing_records`：每次 AI 调用的预授权与结算审计（真实/估算用量、价格快照、扣点、金币/钻石拆分、实收 USD 等）。
- `coin_lots`：金币批次（`granted_amount`、`remaining_amount`、`locked_amount`、`expires_at`、`status`、幂等键）。
- `wallet_transactions.idempotency_key`：钱包流水幂等键。

迁移：

- `2026_12_20_220000_create_ai_billing_tables.php`
- `2026_12_20_220100_migrate_coins_to_lots.php`
  - 历史钻石/金币余额规范为 100 的倍数（零头向上补足）。
  - 历史金币转为一条期初批次，到期时间为迁移时间 + 30 天。
- `2026_12_21_000012_add_model_pricing_to_api_connections.php`：模型计费字段并入 `api_connections`，TTS 支持按秒计费。

## 预授权 → 结算

- 调用前根据输入估算与 `max_tokens` 计算预授权点数，在一个事务中按 FEFO 冻结金币批次，不足部分冻结钻石；余额不足直接拒绝，不调用上游。
- 成功返回后按上游真实 usage 结算：扣减已冻结的金币/钻石并释放多余冻结，多冻结部分退回。实际点数超过预授权时尝试从剩余可用余额补扣，仍不足记入 `uncovered_points` 审计。
- 上游失败 / 取消且无输出：释放全部冻结；部分输出或流式取消：按真实 usage（缺失时按估算并标记 `estimated`）结算。
- 对话与重新生成：OpenAI 兼容 SSE 请求带 `stream_options.include_usage=true`，读取最终 usage 块；无 usage 时使用保守估算。
- 翻译、配图、配语音（消息级创作与直接生成接口）均接入同一预授权 / 结算流程。
- 预授权超时时间默认 10 分钟，超时可由 `billing:maintenance` 释放。

## 后台与命令

- 管理台「对话模型管理 / 生图模型管理 / TTS模型管理」：在模型连接表单中维护价格、计费开关；未配置有效价格的启用模型会被服务端拦截并提示管理员配置。
- 管理台 `/admin/sillytavern-tool/billing-records`「计费记录」：只读查看预授权/结算审计。
- 用户端钱包接口 `GET /wallet` 返回可用余额、最早金币到期时间与金币批次摘要。
- `php artisan billing:maintenance`：释放超时预授权、核销到期金币；建议由定时任务定期执行（钱包查询/入账/调用前也会惰性核销）。

## 上线注意

部署后必须在后台对应模型连接中为实际使用的模型填写启用价格，否则调用会被 503 拦截。当前线上对话连接默认模型 `MiniMax-M3.1-Flash`；生图 `image-01` / `image-01-live`；TTS `speech-2.8-hd` 等模型名需与连接实际使用的模型名完全一致（区分大小写）。

## MiniMax 官方定价落库（2026-12-21）

平台以 USD 计费，因此采用 MiniMax **国际站 USD 官方标价**直接作为用户收费价（不再乘倍率），并通过对话 / 生图 / TTS 模型管理表单写入 `api_connections`，保存时同步到 `ai_model_prices`。

| 类型 | 模型 | 后台字段 / 落库值 | 官方原价与口径 |
| --- | --- | --- | --- |
| 对话 | `MiniMax-M3.1-Flash` | `input_price=0.15`、`output_price=0.60`、`cache_read_price=0.015`（USD / 1M tokens）；`cache_write_price` 留空按输入价 | 官方国际站：输入 $0.15、输出 $0.60、缓存读取 $0.015 / 1M tokens |
| 对话 | `DeepSeek-Flash`（MiniMax 第三方模型，DeepSeek V4.1 Flash 1214） | `input_price=0.30`、`output_price=1.20`、`cache_read_price=0.006`（USD / 1M tokens）；`cache_write_price` 留空按输入价 | 官方国际站高峰价：输入 $0.30、输出 $1.20、缓存读取 $0.006 / 1M tokens；空闲时段官方价 $0.15 / $0.60 / $0.003，静态单价按高峰价托管，可在「对话模型管理」编辑 |
| 生图 | `image-01`、`image-01-live` | `unit_price=0.0035`（USD / 张），各建一条模型连接 | 官方历史模型价：$0.0035 / 张（国内站参考价 ¥0.025 / 张） |
| TTS（HD） | `speech-2.8-hd`、`speech-2.6-hd`、`speech-02-hd` | `unit_seconds=10`、`unit_price=0.01`（USD / 10 秒，即 $0.001/秒） | 官方国际站：$100 / 1M 计费字符 = $0.10 / 1k 字符 |
| TTS（Turbo） | `speech-2.8-turbo`、`speech-2.6-turbo`、`speech-02-turbo` | `unit_seconds=10`、`unit_price=0.006`（USD / 10 秒，即 $0.0006/秒） | 官方国际站：$60 / 1M 计费字符 = $0.06 / 1k 字符 |

**TTS 字符价 → 按秒价的换算假设**：MiniMax 官方按输入字符计费（1 个汉字算 2 个计费字符，英文/标点/空格各 1 个；国内站同步 T2A 为 HD ¥3.50/万字符、Turbo ¥2.00/万字符）。本平台按秒计费，采用约 **10 个计费字符/秒**（约 5 个汉字/秒，对应 1x 语速）作换算基准：

- HD：$0.10 / 1k 字符 ÷ 100 = **$0.001 / 秒** → 每 10 秒 $0.01；
- Turbo：$0.06 / 1k 字符 ÷ 100 = **$0.0006 / 秒** → 每 10 秒 $0.006。

换算值已按后台「每 10 秒收多少 USD」写入；实际结算使用 MiniMax 返回的 `extra_info.audio_length`（毫秒）换算真实秒数，因此不同语速按实际音频时长计费。官方对上游仍按计费字符结算，折算价与实际上游账单之间可能因语速、语言、字符类型存在差异；如上游调价或需调整毛利，直接改模型连接里的计费字段即可。

官方定价来源：

- MiniMax 国际站定价概览（USD）：<https://platform.minimax.io/docs/pricing/overview>
- MiniMax 国内站按量计费 / 定价概览（CNY 及 TTS 字符计量规则）：<https://platform.minimax.cn/docs/pricing/overview>、<https://platform.minimax.cn/docs/guides/pricing-paygo>

## 生图提示词编译层（2026-12-22）

- 新增角色字段 `characters.image_appearance`（longText nullable），后台角色卡与作者工作室可编辑；仅作者/管理员可见，不下发普通用户端。提示词编译时优先使用该外观锚点，留空回退角色 `description` + `personality`。
- `POST /chats/{chat}/messages/{message}/image/prompt`：读取目标助手回复、最近 6 条对话、角色外观锚点、画风预设与用户补充要求，调用当前对话模型输出严格 JSON（英文 `prompt` / 英文 `negative` / 中文 `summary`）。
- 画风预设：自动匹配、日系动画插画、电影感概念艺术、写实摄影、水彩插画、中国水墨、精致插画。
- 编译调用按普通对话 token 计费（`ai_billing_records.purpose=image_prompt`，同样支持金币优先 FEFO → 钻石、预授权/结算、3 分钟超时兜底）；生图本身仍按张单独计费。
- 提示词编译 `max_tokens=4096`（思考模型的思考内容同样占用输出预算，避免较长思考导致空 JSON）；`config/billing.php` 的 `image_prompt_max_tokens` 可调。
- `POST /chats/{chat}/messages/{message}/image` 新增 `negative_prompt`、`prompt_compiled`、`style` 参数：
  - 显式传入 `prompt`（例如编辑后的编译结果）时直接生图；`prompt_optimizer` 对编译结果默认关闭，避免二次改写。
  - 未传 `prompt`（自动配图 / 旧客户端 / 重新生成缺少旧 prompt）时自动调用提示词编译层，再按编译结果生图。
  - 负面提示词与正向提示词保存在 `message_creations.params` / `result`；调用上游生图时在 prompt 末尾追加 `Avoid: <negative>`。
- 用户端手动“生成图片”打开提示词编译弹窗：展示编译结果、消耗点数与编译模型，可切换画风/填写补充要求重新编译、编辑正向和负面提示词、选择画幅后再生成；每次重新编译均独立按 token 扣费。
