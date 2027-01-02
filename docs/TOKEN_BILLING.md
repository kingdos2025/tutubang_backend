# AI 用量计费与钱包批次

## 口径

- 管理员在后台「对话模型管理 / 生图模型管理 / TTS模型管理」的模型连接里直接填写**用户最终收费单价**，系统不再自动乘倍率；保存连接时同步写入结算价格表 `ai_model_prices`。
  - 对话 / 翻译：`input_price`、`output_price`（USD / 1M tokens）；缓存命中、缓存写入可选，留空按输入价。
  - 生图：`unit_price` 为每张图片 USD。
  - TTS：`unit_price` 为每 `unit_seconds` 秒（默认 1 秒）USD；按实际音频时长（毫秒换算秒）结算。
- `US$1 = 10,000 点`；`1 点 = 1 金币 = 1 钻石`的消费购买力。
- 最终积分 = `ceil(原始积分 / 100) × 100`，最低 100 积分；每次调用只取整一次（`point_step=100`、`minimum_points=100`，2026-12-22 起）。历史计费记录保留当时快照，不回溯改算。
- 原始积分：
  - token：`(未缓存输入 × 输入价 + 缓存读 token × 缓存读价 + 缓存写 token × 缓存写价 + 输出 token × 输出价) ÷ 5`（`token_points_divisor=5`，直接除数，不是 USD 换算再乘点数）；例：DeepSeek-Flash 输入 3446、输出 470：`(3446×0.30 + 470×1.20) ÷ 5 = 1597.8 ÷ 5 = 319.56 原始积分 → 向上取整到 100 的倍数 = 400 积分`。
  - 生图：`张数 × 每张收费价 × 10,000`
  - TTS：`音频秒数 / unit_seconds × 每档收费价 × 10,000`
- 扣款顺序：**先扣金币**（30 天有效批次，最早到期 FEFO），不足再扣钻石。
- 钻石只能通过充值产生且不过期；金币通过任务、活动、后台调整等产生，每次发放独立 30 天有效。新入账与调整金额必须为 100 的倍数。
- **对话模型请求总时限 3 分钟（180 秒）**：从发起上游请求开始计时，到 180 秒仍未完整读完响应即中断上游读取；不计正常输出费用，改按 **输入 token 费用 + 500 积分** 结算，再按 100 积分向上取整：
  - `超时扣点 = max(100, ceil((输入 token 原始积分 + 500) / 100) × 100)`
  - 例：输入 token 原始积分 24.5 → `24.5 + 500 = 524.5` → 按 100 向上取整，扣 600 积分
  - 输入 token 优先取已收到的上游 usage；未收到时用发送给模型的 messages 保守估算（按输入收费价，无缓存信息时按未缓存输入价）
  - 已产生的部分正文 / 推理仍保存到消息以便查看，但不计入超时扣点
- 调用前只检查当前实际可用积分是否为正、是否有未结清欠款，**不冻结任何资金**，也不按最大输出 token 预估积分拦截文字生成；固定单价的生图 / 语音仍校验本次成本的可覆盖范围。仅当真的超时结算时才按上面的公式扣款，实际扣款优先用可用余额、再走小额透支
  - 翻译（同一对话模型）同步使用 180 秒总时限与相同超时计费规则
  - 计费审计记录 `usage_source=timeout`，`error` 写明超时原因；前端对话会收到错误事件并展示
- 小额透支（2026-12-22 起，`overdraft_limit_points=500` = $0.05）：
  - **调用期间不冻结资金**：不写 `wallet_accounts.locked_coins / locked_diamonds`，不增加 `coin_lots.locked_amount`，不扣余额；文字生成只要求当前实际可用积分 > 0 且无透支欠款，不按 `max_tokens` 预估值拦截，也不生成预估敞口。
  - 固定单价的生图 / 语音仍按本次固定成本校验「可用余额 + 剩余透支额度 ≥ 本次成本」，在途记录将固定成本写入 `ai_billing_records.estimated_points` 仅作并发透支保护；文字生成的待结算记录 `estimated_points=0`，不参与额度拦截。`held_coins / held_diamonds / held_credit_points` 新记录均为 0（旧列仅用于兼容历史记录）。
  - 回复完成后按真实 usage 结算：直接从可用金币批次（FEFO）→ 可用钻石扣除；超过可用余额的部分记入 `wallet_accounts.billing_debt`（`ai_billing_records.overdraft_points`），单次最多 500，超过额度才记 `uncovered_points`。
  - 有未结清 `billing_debt` 时暂停新的 AI 调用并给出明确提示；充值 / 签到 / 任务奖励 / 后台调增到账时自动抵扣欠款（`WalletService::credit` → `BillingService::settleDebtForUser`），查看 `/wallet` 或发起新调用前也会自动抵扣；抵扣写钱包流水（“AI 计费 · 透支欠款抵扣”）。
  - 抵扣顺序同消费：金币批次 FEFO → 钻石；透支仅作尾部兜底，不得用于规避余额为 0 的账号风控起点。

## 数据结构

- `ai_model_prices`：模型最终收费价结算表（`model_type + model` 唯一），由 `api_connections` 上的计费字段在保存时同步（`api_connection_id`、`unit_seconds` 等）。
- `ai_billing_records`：每次 AI 调用的待结算记录与结算审计（`estimated_points` 预计敞口、真实/估算用量、价格快照、扣点、金币/钻石拆分、透支 `overdraft_points`、实收 USD 等）。
- `coin_lots`：金币批次（`granted_amount`、`remaining_amount`、`locked_amount`、`expires_at`、`status`、幂等键）。
- `wallet_transactions.idempotency_key`：钱包流水幂等键。

迁移：

- `2026_12_20_220000_create_ai_billing_tables.php`
- `2026_12_20_220100_migrate_coins_to_lots.php`
  - 历史钻石/金币余额规范为 100 的倍数（零头向上补足）。
  - 历史金币转为一条期初批次，到期时间为迁移时间 + 30 天。
- `2026_12_21_000012_add_model_pricing_to_api_connections.php`：模型计费字段并入 `api_connections`，TTS 支持按秒计费。
- `2026_12_22_010000_add_billing_overdraft_and_integrity.php`：新增 `wallet_accounts.billing_debt`、`ai_billing_records.held_credit_points`、`ai_billing_records.overdraft_points`。
- `2026_12_22_020000_add_estimated_points_to_ai_billing_records.php`：新增 `ai_billing_records.estimated_points`（不冻结资金的预计敞口）。

## 调用校验 → 按实际用量结算（不冻结资金）

- 调用前只检查当前实际可用积分 > 0 且无透支欠款。文字生成（对话 / 重新生成、翻译、提示词编译等）不按 `messages + max_tokens` 预估积分拦截，也不写预估敞口；固定单价的生图 / TTS 仍按本次实际单价校验可用余额 + 透支额度。两种路径都不锁定/扣减任何金币批次、钻石或钱包字段，只创建 `status=held` 的待结算审计记录。
- 文字生成的待结算记录 `estimated_points=0`；固定成本媒体记录保存本次成本，仅用于并发生图 / 语音的透支额度保护。成功返回后按上游真实 usage 结算：`applySettlement` 直接从当前可用金币批次（FEFO）→ 可用钻石扣除实际积分，仍不足的进入 `overdraft_points`（钱包 `billing_debt`，最多 500）；超过透支额度的部分才记入 `uncovered_points` 审计。扣款前钱包余额/可用积分始终完整可用，结算时才减少。
- 上游失败 / 取消且无输出：仅把待结算记录置为 `released`，无资金扣减/退回（因为从未冻结）；部分输出或流式取消：按真实 usage（缺失时按估算并标记 `estimated`）直接结算。
- 对话与重新生成：OpenAI 兼容 SSE 请求带 `stream_options.include_usage=true`，读取最终 usage 块；无 usage 时使用保守估算。
- 翻译、配图、配语音（消息级创作与直接生成接口）均接入同一无冻结校验 / 结算流程。
- 待结算记录超时时间默认 10 分钟，超时由 `billing:maintenance` 标记释放（不涉及资金冻结）；兼容旧版本仍带冻结字段的记录时会正常释放旧锁定。

## 后台与命令

- 管理台「对话模型管理 / 生图模型管理 / TTS模型管理」：在模型连接表单中维护价格、计费开关；未配置有效价格的启用模型会被服务端拦截并提示管理员配置。
- 管理台 `/admin/sillytavern-tool/billing-records`「计费记录」：只读查看待结算/结算审计（新记录 held_coins / held_diamonds / held_credit_points 均为 0，仅 estimated_points 预计敞口）。
- 用户端钱包接口 `GET /wallet` 返回可用余额、最早金币到期时间与金币批次摘要。
- `php artisan billing:maintenance`：释放超时预授权、核销到期金币；建议由定时任务定期执行（钱包查询/入账/调用前也会惰性核销）。
- `GET /wallet` 新增返回 `billing_debt`、`available_points`（= 可用金币 + 可用钻石 - 欠款）、`overdraft_limit_points`；用户端「会员中心（钻石页签）」、个人页钱包与首页顶栏统一展示可用积分（永久积分 = 原钻石，限时积分 = 原金币）。

## 上线注意

部署后必须在后台对应模型连接中为实际使用的模型填写启用价格，否则调用会被 503 拦截。当前线上对话连接默认模型 `MiniMax-M3.1-Flash`；生图 `image-01` / `image-01-live`；TTS `speech-2.8-hd` 等模型名需与连接实际使用的模型名完全一致（区分大小写）。

2026-12-22 上线款（提交 `9f3a584` / `92eb5bb` / `f06c9af` / `10aa865` / `766eb1e` / `58df34b` / `ead7f6e`）：

- `token_points_divisor=5`、`point_step=100`、`minimum_points=100`、`overdraft_limit_points=500`（均在 `config/billing.php`，可按环境覆盖）；快照写入 `token_points_divisor` / `point_step` / `minimum_points`，旧冻结记录按旧口径结算。
- 取消资金冻结（`58df34b`）：`createHold` 只写入 `estimated_points` 预计敞口并做额度校验，不修改 `locked_coins / locked_diamonds / coin_lots.locked_amount`、不写 held 金额；回复成功后直接按实际 usage 从可用余额扣款，不足进入 `overdraft_points`（≤500 欠款）。进行中短会话预计敞口：MiniMax-M3.1-Flash 200 积分、DeepSeek-Flash 300 积分（随上下文和 `max_tokens` 变化），仅占并发校验，钱包余额不变。
- 生产 API 回归 52/52 通过：请求进行中轮询 `/wallet` 4 次采样可用积分仍为 500、`locked_diamonds=0`、`locked_coins=0`、`available_points=500`；结算后才扣 100（余额 500→400）。DeepSeek 短消息输入 100 / 输出 179 tokens，加权 244.8 → 48.96 → 实扣 100；MiniMax-M3.1 短消息 31.47 → 4.974 → 100，`estimated_points=200` 且 `held_*` 全 0。用户 B 初始 100 积分发送长消息（预计 600，仍不冻结）：实际输入 2501 / 输出 37，加权 794.7 → 158.94 → 200，结算 100 钻石 + 100 透支欠款；欠款期间拦截且不新增记录；充值 500 自动抵扣 100 剩 400；超长消息预计 1400 > 可用 400 + 透支 500 被拦截（新文案“本次预计最多需消耗…剩余可透支额度 500 积分，还差 500 积分”，无“冻结/预授权”），余额 400 不变、无欠款、无新记录；结清后短消息原始 9.3 → 100，余额 400→300。测试临时用户/角色/会话已清理。

## 2027-01-02 文字生成额度校验调整

- 文字生成不再按最大输出 token 预估“最多需消耗”拦截：只要当前实际可用积分大于 0 且没有透支欠款，就可以发送；完成后按真实 usage 结算，余额不足部分按 500 透支额度进入欠款，超过部分才记 `uncovered_points`。
- 文字生成待结算记录 `estimated_points=0`，不参与并发额度占用；固定单价的生图 / 语音保留“可用余额 + 透支额度 ≥ 本次成本”的校验，提示文案改为“本次需要 X 积分…”。
- 自动化测试 `TokenBillingAllowanceTest` 4 项通过：大 `max_tokens` 不拦截正余额文字生成、按实际 usage 扣费、可用积分为 0 仍拦截、固定单价生图余额不足仍拦截。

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
- 编译调用按普通对话 token 计费（`ai_billing_records.purpose=image_prompt`，同样支持金币优先 FEFO → 钻石、无冻结调用校验/结算、3 分钟超时兜底）；生图本身仍按张单独计费。
- 提示词编译 `max_tokens=4096`（思考模型的思考内容同样占用输出预算，避免较长思考导致空 JSON）；`config/billing.php` 的 `image_prompt_max_tokens` 可调。
- `POST /chats/{chat}/messages/{message}/image` 新增 `negative_prompt`、`prompt_compiled`、`style` 参数：
  - 显式传入 `prompt`（例如编辑后的编译结果）时直接生图；`prompt_optimizer` 对编译结果默认关闭，避免二次改写。
  - 未传 `prompt`（自动配图 / 旧客户端 / 重新生成缺少旧 prompt）时自动调用提示词编译层，再按编译结果生图。
  - 负面提示词与正向提示词保存在 `message_creations.params` / `result`；调用上游生图时在 prompt 末尾追加 `Avoid: <negative>`。
- 用户端手动“生成图片”打开提示词编译弹窗：展示编译结果、消耗点数与编译模型，可切换画风/填写补充要求重新编译、编辑正向和负面提示词、选择画幅后再生成；每次重新编译均独立按 token 扣费。
