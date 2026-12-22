# 角色回复级 AI 创作（message_creations）

`AI 创作` 不再是与某条回复无关的独立入口；每条 `assistant` 消息下直接提供：
**复制 / 翻译 / 生成图片 / 生成语音**。其中复制在浏览器本地完成，不落库；
翻译、图片、语音都以消息为来源持久化并随消息列表返回。

## 数据表 `message_creations`

| 字段 | 说明 |
| --- | --- |
| `tenant_id` / `user_id` / `chat_session_id` / `chat_message_id` | 归属与会话、来源消息；`chat_message_id` 外键级联删除 |
| `type` | `translation` / `image` / `voice` |
| `status` | `pending` / `completed` / `failed` |
| `source_hash` / `source_text` | 来源回复快照，用于去重与审计 |
| `params` | 请求参数：目标语言、模型、比例、音色、语速、格式等 |
| `result` | 成功结果：译文、图片 `files/urls`、音频 `file/url/duration_ms` 等 |
| `provider` / `model` / `latency_ms` / `error` | 上游与诊断信息 |

同一消息的同一目标语言译文、同一参数的语音默认复用最近一次 `completed` 记录；
传 `refresh=true` 或切换参数会重新生成。失败记录保留，用于重试和排障。

## 接口（均在 `auth:sanctum + active` 下）

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| `GET` | `/api/v1/chats/{chat}/messages` | 每条消息附带 `creations` 数组（按生成顺序） |
| `POST` | `/api/v1/chats/{chat}/messages/{message}/translate` | `target_lang?`（`zh-CN/zh-TW/en/ja/ko`，留空自动中英互译）、`refresh?` |
| `POST` | `/api/v1/chats/{chat}/messages/{message}/image/prompt` | 编译生图提示词：`style?`（`auto/anime/cinematic/realistic/watercolor/ink/illustration`）、`hint?`；按对话 token 独立计费 |
| `POST` | `/api/v1/chats/{chat}/messages/{message}/image` | `prompt?`（留空时服务端自动编译）、`negative_prompt?`、`prompt_compiled?`、`style?`、`model?`、`aspect_ratio?`、`n?`、`prompt_optimizer?` |
| `POST` | `/api/v1/chats/{chat}/messages/{message}/voice` | `voice_id?`、`model?`、`speed?`、`volume?`、`pitch?`、`format?`、`refresh?`；文本默认取回复正文（≤2000 字） |

- 仅允许对 `assistant` 消息调用；用户消息返回 422。
- 翻译使用当前会话绑定或可用的 `chat` 连接；生图 / 语音使用对应的 `image` / `tts` 连接（优先已启用、`priority` 最小）。
- 文件仍保存在 `storage/app/generations/{images,voices}`，通过 `/api/v1/media/{images,voices}/{file}` 公开读取。
- 旧的 `/images`、`/voices`、`/images/generate`、`/voices/generate` 仅保留兼容；前端已移除独立「AI 创作」抽屉和「绘图」页面入口。
- 生图遇到上游瞬时失败（RPC 超时、空 `image_urls`、下载失败等）会自动重试一次；余额不足、鉴权、参数错误等确定性错误不重试。最终失败时释放预授权，不扣用户费用；失败记录保留用于排障。
- 前端点击「生成图片」时只发一次 `POST /chats/{chat}/messages/{message}/image`（不传 `prompt`），由后端静默完成提示词编译 + 出图，不弹参数窗、不额外打断用户；编译失败会随该请求返回错误。
- 配图生成完成后，图片卡片提供「编辑参数」与「重新生成」两个入口：「编辑参数」回填已保存的正向 / 负面提示词、`aspect_ratio`、`style`，可手动修改提示词 / 画幅，或切换画风 / 重新编译提示词（切换画风或点击重新编译会调用 `/image/prompt`，按对话 token 计费）；「重新生成」直接沿用记录里的参数重发一张，不重新编译提示词，只按张计费。

## 数据保留口径

- `message_creations` 只通过 `chat_message_id` 外键级联到 `chat_messages`；删除角色卡（用户 / 管理员删除均为 `characters` 软删除）不会删除用户的会话、消息、配图 / 语音创作记录或已生成的媒体文件。
- 即使把角色行物理删除，`message_creations` 记录仍保留（没有角色外键）；但成就页按 `session.character` 取角色名 / 头像，删后无法回溯，只能显示为通用「AI 创作」。如需长期保留角色信息，应在创作记录里冗余快照角色名 / 头像。
- 管理员在管理台彻底删除对话时会物理删除 `chat_messages`，对应 `message_creations` 会随外键级联删除；已写入磁盘的图片 / 音频文件当前不会随之清理（需另行清理任务）。
- 钱包余额与钱包流水直接归属 `users`，与角色卡、消息无关联，不受删除角色卡影响。
