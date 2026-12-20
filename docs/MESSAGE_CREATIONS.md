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
| `POST` | `/api/v1/chats/{chat}/messages/{message}/image` | `prompt?`（留空取回复正文）、`model?`、`aspect_ratio?`、`n?`、`prompt_optimizer?` |
| `POST` | `/api/v1/chats/{chat}/messages/{message}/voice` | `voice_id?`、`model?`、`speed?`、`volume?`、`pitch?`、`format?`、`refresh?`；文本默认取回复正文（≤2000 字） |

- 仅允许对 `assistant` 消息调用；用户消息返回 422。
- 翻译使用当前会话绑定或可用的 `chat` 连接；生图 / 语音使用对应的 `image` / `tts` 连接（优先已启用、`priority` 最小）。
- 文件仍保存在 `storage/app/generations/{images,voices}`，通过 `/api/v1/media/{images,voices}/{file}` 公开读取。
- 旧的 `/images`、`/voices`、`/images/generate`、`/voices/generate` 仅保留兼容；前端已移除独立「AI 创作」抽屉和「绘图」页面入口。
