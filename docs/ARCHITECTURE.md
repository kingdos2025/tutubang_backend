# xiangcaoai 后端架构设计（tutubang_backend）

## 1. 定位

`tutubang_backend` 是 `xiangcaoai`（React 客户端 UI）的后端服务，同时承担两类职责：

1. **管理员工具台**：把 SillyTavern 的核心配置能力（角色卡、世界书、API 连接、生成预设、提示词、插件）搬到服务端统一托管。
2. **对外多客户 SaaS**：登录鉴权、用户与会员管理、支付、钱包、任务中心、对话与社区。

技术栈：Laravel 13 + MySQL 5.7（本地）/ PHP 8.3。

## 2. 分层与租户模型

```
xiangcaoai (React)  ──HTTP/SSE──▶  tutubang_backend (Laravel API)
                                  ├─ 平台层：tenants, 全局配置
                                  ├─ 管理域：角色卡 / 世界书 / API 连接 / 预设 / 插件
                                  ├─ 对话域：会话 / 消息 / 同步实体 / SSE 流式代理
                                  ├─ 账户域：用户 / 会员 / 钱包 / 支付
                                  └─ 运营域：任务 / 通知 / 社区 / 审计
```

- `tenants` 支持白标租户；管理配置表普遍带可空 `tenant_id`：`NULL` 表示平台全局配置，非 `NULL` 表示租户覆盖。
- `users.tenant_id` 决定用户归属；`role` 区分 `super_admin / admin / creator / user`。
- 所有 API 密钥、渠道密钥均以密文列存储（`*_encrypted`），通过 Laravel encrypter 加解密，绝不下发前端。

## 3. 与 SillyTavern 的字段映射

| SillyTavern 概念 | 后端表 | 说明 |
| --- | --- | --- |
| Chara Card V3 `data.*` | `characters` | name/description/personality/scenario/first_mes/mes_example/creator_notes/system_prompt/post_history_instructions/alternate_greetings/tags/character_version 全量落列 |
| PNG 内嵌 `chara`/`ccv3` tEXt chunk | 导入解析器（后续实现） | 解析后写入 `characters`，图片存入对象存储 |
| worldinfo JSON (`entries`) | `world_books` + `world_book_entries` | key/keysecondary/constant/selective/depth/sticky/cooldown/probability/group 等字段一一对应 |
| OpenAI Settings / Preset | `model_presets` + `prompt_templates` | temperature/top_p/top_k/min_p/repetition_penalty/prompts/prompt_order |
| `secrets.json` / `proxies` | `api_providers` | 服务商账户：driver / base_url / 各类型 Base URL / api_key_encrypted / reverse_proxy |
| 服务商可选模型目录 | `api_provider_models` | provider_id / model_type(chat,image,tts) / model_id / label / metadata |
| 平台在售模型 / 价格 | `api_connections` | 只保存 model_type / default_model / 售价 / 启停，通过 api_provider_id 引用服务商；保留旧表名和旧外键名兼容会话、预设、计费记录 |
| extensions | `plugins` + `plugin_settings` | 租户级与用户级配置分离 |
| `swipes` / chat jsonl | `chat_messages.swipes` | 同一消息多版本，配合 `active_swipe` |

**服务商与模型分离（2026-12-26）**：服务商资料、API Key、各类型 Base URL 只存 `api_providers`；服务商可供添加的上游模型存 `api_provider_models`，按 `model_type=chat|image|tts` 严格分型。新模型必须从所属服务商同类型的模型目录中选择，同一个服务商内不能重复添加同一模型；停用服务商会让其下所有模型立即对用户不可用。`api_connections` 沿用旧表名/外键，但只保存已添加的模型类型、上游模型 ID、售价与启停。

`api_connections.model_type` 把模型分为三类：`chat`（对话模型，默认）、`image`（生图模型）、`tts`（TTS模型）；`/admin/api-connections?model_type=...` 和 `/admin/api-providers/{provider}/models?model_type=...` 都必须按类型读取，对话、生图、语音列表互不混用。管理台分别提供「服务商管理」「对话模型管理」「生图模型管理」「TTS模型管理」。

- 对话模型：`provider` 可选 `openai / minimax / anthropic / gemini / opencode / custom`；预设与聊天只会绑定/选用 `chat` 连接。选择 `opencode` 时走 OpenCode Console 的 OpenAI 兼容网关 `https://opencode.ai/inference/openai/v1`（Chat Completions）：`base_url` 留空自动使用该地址，`default_model` 留空自动使用 `minimax-m3`。OpenCode 的免费模型只允许官方客户端调用，本站作为外部应用需配置可用的付费模型；OpenCode Go 套餐请把 `base_url` 改为 `https://opencode.ai/inference/go/openai/v1`。
- 生图 / TTS模型：支持 `minimax` 与 `rbq`。`minimax` 走原 `/v1/image_generation` / `/v1/t2a_v2`；`rbq` 生图走 NovelAI 兼容的 `/ai/generate-image`（ZIP 返回 PNG），语音走 OpenAI TTS 兼容的 `/v1/audio/speech`。`/media/options` 汇总全部 `status=active` 的连接模型，用户选中的模型决定实际使用的连接（不一定是 `priority` 最小的那条）；MiniMax 的默认地址与模型保持原样。没有任何启用连接时仍回退 `.env` 的 `MINIMAX_API_KEY` / `MINIMAX_MEDIA_BASE_URL`。

## 4. 数据表清单（31 张业务表）

### 账户与租户
| 表 | 用途 |
| --- | --- |
| `tenants` | 租户、域名、状态、设置 |
| `users` | 原有表扩展：租户/角色/状态/等级/钻石金币/VIP/邀请码 |
| `user_profiles` | 昵称、简介、性别、社交链接、偏好 |

### 管理员配置域
| 表 | 用途 |
| --- | --- |
| `api_providers` | AI 服务商账户、接口驱动、各类型 Base URL、加密 API Key / 代理密码、连通状态 |
| `api_provider_models` | 服务商提供的上游模型目录（chat / image / tts 分型，含可选元数据） |
| `api_connections` | 已添加的模型条目：引用服务商与目录模型，保存售价、计费和启停 |
| `model_presets` | 生成参数与提示词序列 |
| `prompt_templates` | 可复用提示词模板 |
| `plugins` / `plugin_settings` | 插件目录与租户/用户级设置 |
| `payment_channels` | 支付渠道配置（加密） |

### 角色与世界域
| 表 | 用途 |
| --- | --- |
| `characters` | 角色卡主表（V3 字段 + 发布状态 + 统计） |
| `tags` / `character_tag` | 角色标签与多对多关联 |
| `world_books` / `world_book_entries` | 世界书与条目（完整 SillyTavern 字段） |
| `character_world_book` | 角色绑定世界书 |

### 对话域
| 表 | 用途 |
| --- | --- |
| `chat_sessions` | 会话、角色、预设、连接、上下文、Token/成本 |
| `chat_messages` | 消息、推理内容、swipes、模型、延迟、状态 |
| `sync_entities` | 兼容 xiangcaoai 现有 PartySocket `useCollection` 协议的通用实体表 |

### 会员与支付域
| 表 | 用途 |
| --- | --- |
| `membership_plans` | 会员套餐（周/月/季/半年） |
| `user_memberships` | 用户会员有效期 |
| `wallet_accounts` / `wallet_transactions` | 钻石/金币余额与流水账本 |
| `orders` / `payments` / `refunds` | 订单、支付、退款 |

### 运营与社区域
| 表 | 用途 |
| --- | --- |
| `tasks` / `user_tasks` | 任务定义与按周期进度/领取状态 |
| `user_follows` / `user_favorites` | 关注与收藏 |
| `notifications` | 站内/Telegram/邮件通知 |
| `admin_audit_logs` | 管理员操作审计 |

框架自带表：`cache`、`cache_locks`、`jobs`、`job_batches`、`failed_jobs`、`sessions`、`migrations`、`password_reset_tokens`。

## 5. 最终技术选型（一步到位）

| 层面 | 方案 | 说明 |
| --- | --- | --- |
| 认证 | **Laravel Sanctum** | SPA 使用 HttpOnly Cookie + CSRF（`GET /sanctum/csrf-cookie`）；第三方/管理台使用 Bearer Token + abilities（`chat:use` / `content:manage` / `admin:*` / `*`） |
| API | **REST v1** | 统一前缀 `/api/v1`，资源化路由，统一响应 `{success, message, data}`，分页统一 `per_page` |
| 实时 | **Laravel Reverb + WebSocket 广播** | Pusher 协议，私有频道；事件继承 `ShouldBroadcast` |
| 广播链路 | 事件 → database 队列 → `queue:work` → Reverb → 客户端 | **必须启动队列 worker**，否则事件不会发出 |
| 多租户 | `tenant_id` 可空 = 平台全局 | 查询统一走 `ApiController::scopedQuery()`，超管可用 `?tenant_id=` 切换视角 |
| 密钥 | Eloquent `encrypted` cast | API Key / 渠道配置加密落库，Resource 层不输出密文 |

## 6. API 端点（已实现）

| 分组 | 主要端点 |
| --- | --- |
| 认证 | `POST /api/v1/auth/register/code`（发送注册邮箱验证码）、`POST /api/v1/auth/register`（必填 `code`）、`/login`、`/logout`、`GET /me`、`GET /tenants` |
| 角色卡 | `/api/v1/characters` CRUD、`POST /characters/import`、`POST /characters/{id}/publish`、`GET /tags` |
| 世界书 | `/api/v1/world-books` CRUD、`GET/POST/PUT/DELETE /world-books/{id}/entries[/{entry}]` |
| 管理配置 | `/api/v1/admin/api-providers[/{id}/test]`、`/admin/api-providers/{id}/models?model_type=...`、`PUT /admin/api-providers/{id}/models/{type}`、`/admin/api-connections`、`/admin/presets`、`/admin/prompts`、`/admin/plugins[/{id}/toggle|settings]`、`/admin/payment-channels`、`/admin/tags`、`/admin/admin-tasks`、`/admin/users`、`POST /admin/notifications` |
| 对话 | `GET/POST /api/v1/chats`、`GET /chats/{id}`、`GET/POST /chats/{id}/messages`（POST 为 SSE）、`POST /chats/{id}/stop` |
| 会员支付 | `/api/v1/membership-plans`、`/api/v1/orders`、`POST /orders/{id}/cancel`、`POST /api/v1/payments/callback`、`GET /wallet`、`GET /wallet/transactions`、`POST /wallet/adjust` |
| 任务中心 | `GET /api/v1/tasks`、`GET /tasks/{id}/progress`、`POST /tasks/{id}/claim` |
| 社区 | `GET /leaderboard`、`GET /authors`、`POST/DELETE /follows/{user}`、`POST/DELETE /favorites/{character}`、`GET /notifications`、`PUT /notifications/{id}/read` |

## 7. WebSocket 频道与事件

| 频道 | 授权 | 用途 |
| --- | --- | --- |
| `private-platform` | 仅超管 | 平台级配置变更、角色卡发布 |
| `private-tenant.{id}` | 租户成员/超管 | 租户内角色、世界书、订单状态 |
| `private-user.{id}` | 本人/超管 | 钱包变动、任务奖励、通知 |
| `private-chat.{sessionId}` | 会话所有者/超管 | 新消息推送 |

事件统一携带 `occurred_at`：`resource.changed`、`chat.message.created`、`wallet.changed`、`task.completed`、`notification.created`。客户端 refetch 权威数据，WS 只作为变更通知。

## 8. 本地运行

```bash
# 1. MySQL 已在 3306 运行，Laravel dev server 在 8000
php artisan migrate --force
php artisan db:seed --force

# 2. WebSocket 服务
php artisan reverb:start --host=127.0.0.1 --port=8080

# 3. 广播队列 worker（不可省略）
php artisan queue:work --tries=1

# 4. 前端 SPA 流程
GET /sanctum/csrf-cookie → POST /api/v1/auth/login → Echo.private('tenant.'+id).listen('.resource.changed', ...)
```

种子账号：`admin@xiangcao.local / Admin@123456`（超管）、`user@xiangcao.local / User@123456`（普通用户）。

## 9. 关键约定

- 任务进度用 `user_tasks.period_key`（如 `2026-12-18`）区分每日周期，避免跨天覆盖。
- 钱包采用复式账本：`wallet_transactions` 只追加，`wallet_accounts` 与 `users` 冗余余额，必要时可对账重算。
- 管理端写操作一律写 `admin_audit_logs`。
- 对话 SSE 输出 `meta → delta → done / error`；当前上游 API 使用非流式请求再分片下发，后续可替换为真实上游流式转发。
- `POST /api/v1/payments/callback` 目前只做状态推进，**生产环境必须先校验渠道签名**。

## 10. 当前状态

- ✅ 31 张业务表 + `personal_access_tokens` 已迁移；Sanctum / Reverb 已安装配置。
- ✅ 统一 API v1、模型、资源、请求校验、租户作用域、广播事件与私有频道已实现。
- ✅ 端到端验证通过：登录 → Bearer 鉴权 → 角色创建 → 队列 → Reverb → WebSocket 收到 `resource.changed`。
- ⏳ 待业务细化：支付渠道真实 SDK 与签名校验、上游 SSE 真流式转发、角色卡 PNG tEXt 导入、任务触发器调度、前端 Echo 接入。
