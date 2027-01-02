<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

# tutubang_backend

## AI 服务商与模型管理结构（2026-12-26）

- `api_providers`：独立存储服务商名称、接口驱动、根地址/分类型 Base URL、API Key（Laravel encrypted cast）、连通状态。后台 `GET/POST/PUT/DELETE /api/v1/admin/api-providers` 管理，API Key 只写不回显。
- `api_provider_models`：服务商模型目录，`model_type` 严格区分 `chat` / `image` / `tts`。`GET /api/v1/admin/api-providers/{id}/models?model_type=chat|image|tts` 必须指定类型；`PUT .../models/{type}` 更新该类型目录。
- `api_connections`：已添加到平台的模型条目，只保存 `api_provider_id`、`model_type`、`default_model`、收费价与启停状态。新增时必须选择服务商，并只能从该服务商对应类型的模型目录中选择；同一服务商内不可重复添加。
- 运行时会话/计费仍沿用 `api_connections.id` 及旧类名，服务商密钥与 Base URL 由 `ApiConnection` 的只读访问器从 `ApiProvider` 读取，历史数据由迁移 `2026_12_26_120000_split_api_providers_and_model_catalog` 自动回填。
- 多模态生成（2026-12-29）：`GET /api/v1/media/options` 会汇总**全部**已启用（且所属服务商也启用）的 `image` / `tts` 模型连接，不再只取优先级最高的那一条；`voices_by_model` 按 TTS 模型给出各自服务商的音色目录。`driver=rbq` 的生图走 NovelAI 兼容的 `/ai/generate-image`（返回 ZIP，自动解包 PNG；`aspect_ratio` 映射为宽高），语音走 OpenAI TTS 兼容的 `/v1/audio/speech`，音色从 `/v1/audio/voices` 读取并缓存。`driver=minimax` 仍走原有协议。

Hostinger 托管站点自动同步仓库。
- 站点：able-lightslategray-grasshopper-79.hostingersite.com
- 部署分支：main，源目录 ./，根目录 public_html
- 推送即触发 Hostinger 自动部署

## 对话调试器（仅超级管理员）

- 新表 `chat_model_call_logs`：每次真实调用对话模型（发送消息 / 重新生成 / 生图提示词编译）记录完整上游请求体 `request_payload`（对话为 `PromptAssemblyService` 组装后的最终 `messages`，生图提示词编译为 system + user 编译消息）、去掉 `messages` 后的参数 `request_options`、本次实际返回的完整输出 `response_content` 与可选思考内容 `response_reasoning`、模型 / 预设 / 会话 / 调用者快照、消息数、提示词字符数、状态、耗时、tokens、费用与错误摘要。失败或手动停止时也保留已收到的部分输出；旧记录没有输出字段时前端按“未记录输出”展示。不记录 API Key、请求头或上游地址。
- `ChatController::send()` / `regenerate()` 在计费预授权成功后通过 `ChatModelCallLogger` 写入 pending 记录，`relayUpstream()` 在 `completed / failed / stopped` 时回填结果；`MessageCreationService::compileImagePrompt()` 对每次上游编译尝试写入 `call_type=image_prompt` 记录（首失败后的纠正重试单独一条），并回填正文、思考内容、finish_reason、空正文/解析失败原因与 tokens。记录功能故障只写日志，不影响正常调用。
- 读取接口（`auth:sanctum + active + admin + super_admin`，控制器内再校验一次）：
  - `GET /api/v1/admin/debugger/model-calls`：分页摘要，支持 `session_id`、`status`、`call_type`、`model`、`search`、`page`、`per_page`（≤100）。
  - `GET /api/v1/admin/debugger/model-calls/{id}`：单次调用详情，含完整最终请求 `request`、`request_options` 与完整输出 `response`（`content` / `reasoning_content`）。
- 仅 `role=super_admin` 可访问；普通 `admin`、`creator`、`user` 均返回 403。管理台「对话管理」里的「提示词调试」入口也只对超管显示，并自动按当前会话筛选。
- 管理员彻底删除会话（`DELETE /api/v1/admin/chats/{id}`）时，同一事务内物理清除该会话的全部调试记录。

## 生图提示词模型来源设置

- 新表 `image_prompt_settings`：平台全局一条（`tenant_id=null`），租户可保存自己的一条覆盖配置。`follow_chat_model=true`（默认）时，生图提示词编译使用会话当前选中的对话连接与模型（会话 `context.model` 在已启用连接目录内优先，否则回退连接默认模型）；`follow_chat_model=false` 时，固定使用配置的 `api_connection_id` 对应服务商连接与 `model`。
- 后台入口：管理工作台「核心配置 → 生图提示词设置」（`/admin/sillytavern-tool/image-prompt`），开关打开即跟随当前使用的对话模型，关闭后才显示并启用自定义服务商连接 / 模型输入；保存写入审计日志。
- 接口：`GET /api/v1/admin/image-prompt-setting`、`PUT /api/v1/admin/image-prompt-setting`（管理员）。关闭跟随时必须同时提交有效的启用对话连接与非空模型名，否则 422。`config/billing.php` 的 `image_prompt_model` 仅作为新配置的默认自定义模型建议值。

## 用户全链路能力（2026-12-20）

- 后端 `main` 最新提交包含：USDT (TRC-20) 充值订单与链上核验、对话设置 / 重生成 / 撤回 / 停止 / 开场白落库、普通用户自助创建与发布自己的角色卡、任务触发与并发领取保护、钱包入账行锁、世界书关键词触发修复。
- 用户侧接口前缀：`/api/v1`；旧的无签名 `POST /api/v1/payments/callback` 已移除（404），所有支付必须经服务端链上验证。
- **USDT 收款配置**：管理员在后台“支付渠道”新增渠道，driver 选择 **USDT (TRC-20)**，配置 `config` JSON：`wallet_address`（必填，TRON 主网收款地址）、`rate`（1 USDT 折合 USD，默认 1）、`confirmations`（默认 19）、`contract`（默认主网 USDT 合约）、可选 `api_key`（TronGrid）。当前生产未配置启用渠道，配置并启用前用户端显示未开通。
- 生产 `payment_channels.driver` 历史 ENUM 不含 `usdt_trc20`，后端以 `driver=manual + config.gateway=usdt_trc20` 持久化并由模型访问器对后台 / 用户侧统一还原为 `usdt_trc20`，无需数据库迁移。
- 链上核验：TronGrid Transfer 事件为主源，遇到 429 / 5xx / 网络异常自动降级 Tronscan transaction-info；校验 USDT 合约、收款地址、金额合计、交易成功状态与区块确认数；已确认明细与最新区块短期缓存降低限速压力；同一 TxID 全局防重放、同订单重复提交幂等。
- **可选环境变量**（`.env.example` 已补充注释）：`TRONGRID_API_KEY`、`TRONGRID_BASE_URL`、`TRONSCAN_BASE_URL`、`MINIMAX_API_KEY` / `MINIMAX_BASE_URL` / `MINIMAX_MEDIA_BASE_URL`。也可在后台支付渠道 / 模型连接里配置密钥，加密落库。
- 新增接口摘要：`GET /payment-options`、`POST /orders/{id}/submit-tx`、`GET /chat/options`、`PATCH|PUT /chats/{id}`、`DELETE /chats/{id}`、`POST /chats/{id}/regenerate`、`DELETE /chats/{id}/messages/last`、`POST /characters/{id}/unpublish`、`POST /uploads/image`（登录用户，角色封面）；`POST /orders` 现在只接受 USDT 渠道并返回收款信息。
- 注意事项：正常用户只能看到公开 / 默认 / 自己的预设与公开 / 自己的世界书（生产预设均私密非默认、世界书为 0，故用户端下拉为空属权限正常）；任务表暂无 `publish_card` 任务记录，发布动作已接线，需后台新增任务后显示。AI 生图 / TTS 尚未扣费或限额。
- 多人设（2026-12-20）：`users.preferences.personas`（最多 20 个，`[{id,name,description}]`）+ `active_persona_id`（新会话默认）；`chat_sessions.context.persona_id` 保存当前对话选择，会话间互不影响；`persona_name/persona_description` 保留为默认人设兼容镜像，旧单人人设自动识别为 `legacy-default`；`PersonaService` 负责校验 / 解析，`PromptAssemblyService` 与开场白变量使用会话人设按需回退默认或账号昵称。接口通过 `PUT /preferences`、`POST /chats`、`PATCH /chats/{id}`、`GET /chat/options` 读写。
- 完整用户链路、后台配置与实测记录见前端仓库文档 `docs/USER_FLOW.md`（药草88号）。

## 邮箱注册验证码（2026-12-26）

- 注册改为邮箱验证码校验：`POST /api/v1/auth/register/code`（无需登录，body `{ email }`）发送 6 位数字验证码；`POST /api/v1/auth/register` 新增必填 `code`，校验通过才创建账号并写入 `email_verified_at`。
- 验证码表 `registration_verification_codes`（迁移 `2026_12_26_000001_create_registration_verification_codes_table.php`），只存 HMAC-SHA256 摘要；默认 10 分钟有效、60 秒内不可重发、最多输错 5 次；重发后旧验证码立即失效。
- 防刷：同一邮箱每天最多 10 次、同一 IP 每小时最多 20 次；邮件发送失败会删除本次验证码、不占冷却与次数，用户可立即重试。
- 邮件同步发送，不依赖队列 worker：`App\Services\RegistrationVerificationService`、`App\Mail\RegistrationVerificationCode`、`resources/views/emails/registration-verification-code*.blade.php`。
- **生产必须配置真实 SMTP**：当前线上 `.env` 仍为 `MAIL_MAILER=log`，发送接口会明确返回 503「邮件服务尚未配置」，不会假成功。配置 `MAIL_MAILER`、`MAIL_SCHEME`、`MAIL_HOST`、`MAIL_PORT`、`MAIL_USERNAME`、`MAIL_PASSWORD`、`MAIL_FROM_ADDRESS`、`MAIL_FROM_NAME` 后即可发信（示例见 `.env.example`）。
- 本地联调可在 `.env` 设置 `REGISTRATION_ALLOW_LOG_MAILER=true`，让验证码写入 `storage/logs/laravel.log`（生产保持 `false`）。

## MVU 正文与角色状态分离（2027-01-01）

- 不新增状态表、不需要数据库迁移：每轮补丁保存在助手消息 `meta.mvu`，`MvuService` 按顺序回放消息（加上角色卡 `[initvar]` 初值）得到当前状态，因此重新生成 / 撤回天然回滚，也不会把完整变量树下发给会话列表。
- `App\Services\MvuService` 解析 AI 回复中的 `<UpdateVariable><Analysis>…</Analysis><JSONPatch>…</JSONPatch></UpdateVariable>`，支持 `replace` / `delta` / `insert` / `add` / `remove` / `move` / `copy` / `test`，兼容无前导 `/` 的路径、`~0/~1` 转义、`move.to` 目标别名与代码块包裹的 JSON。`MvuService` 在写库前把正文与变量块拆开，正文存入 `chat_messages.content`，分析、补丁、警告和应用数量存入 `meta.mvu`。
- 兼容角色卡 Zod schema 预置但状态快照尚未包含的性癖节点：首个 `delta` 命中缺失的 `/主角/快感状态/性癖/<名称>/经验` 时，自动补齐 `{经验: 0, 等级: 0}` 并按 0 起算。消息列表展示时按当前补丁逻辑重算应用警告，不再沿用 `meta.mvu.warnings` 中已被修复的旧警告。
- `ChatController::send()`、`regenerate()`、`withdrawLast()`、`seedGreeting()` 已接入：回复落库时清理正文并把补丁写入 `meta.mvu`；后续状态从剩余消息重放得出。`MessageCreationService` 的翻译 / 生图 / 语音也会自动忽略旧消息里的变量块。
- `PromptAssemblyService` 会清理历史助手消息中的变量块，渲染 `{{format_message_variable::stat_data…}}` / `{{get_message_variable::…}}` / `{{stat_data}}` 等常见 MVU 变量宏，并把当前状态作为 `<status_current_variable>` 独立 system 区块注入最近一条用户消息之前；同时附带 `<mvu_update_reminder>`，要求每轮正文后继续输出 `<UpdateVariable>`，没有变化时输出空 `JSONPatch` 数组。`$` 隐藏变量不会下发给模型或前端。
- `GET /api/v1/chats/{id}/messages` 对旧消息按顺序回放并返回清理后的 `content` 与每条助手消息的 `mvu`（含 `state_after` 快照、本轮 `display`、分析、补丁、警告）。模型某一轮漏输出变量块时，后端与前端都会沿用上一轮状态显示角色档案（`has_update=false`、`carried_forward=true`），状态栏不会从第二轮开始消失。
- 解析 / 补丁单元测试：`tests/Unit/MvuUpdateVariableTest.php`；接口、提示词、回滚与 SSE 落库集成测试：`tests/Feature/ChatMvuIntegrationTest.php`。
