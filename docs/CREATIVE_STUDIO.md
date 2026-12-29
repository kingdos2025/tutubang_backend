# AI 创作工作台（服装库 / 分镜 / 漫画 / 配音）

## 用户入口

角色回复下方操作栏新增「AI 创作」，打开工作台后有四个页签：

- **AI 分镜**：导演模型先把回复解析为多个镜头计划，用户确认后逐镜头或整组生图，可改提示词、单镜重画。
- **AI 漫画**：导演模型先按页/格生成计划，每格独立调用生图；对白、旁白作为文本气泡叠加在画格上，可编辑文案、单格重画。
- **角色配音**：为角色绑定音色与旁白音色，将回复拆成可朗读台词段，每段独立合成、独立播放；可改说话人与台词、重录。
- **服装库**：用户级服装标签资产（可限定角色）、当前对话穿搭（服装库选择或手写标签）。AI 分镜/漫画会把生效服装标签带入提示词。

现有「生成图片」「生成语音」和翻译仍走原 `message_creations` 链路，不受新工作台影响。

## 统一创作模型

新增三组持久化对象：

| 表 | 用途 |
| --- | --- |
| `creative_runs` | 一次计划/生成任务：类型、状态、参数、所属消息、聚合计数、`next_event_seq` |
| `creative_items` | 任务下的子项：镜头/画格/配音片段，语义 `spec`、编译后 `prompt`、产物文件、独立状态与错误 |
| `creative_events` | 追加式进度事件：`seq`、类型、可选子项 ID、载荷 |

状态流转：`queued → planning → planned → generating → completed / partial / failed`，用户也可以在未完成时 `cancelled`。
`failed` 子项可单独重试；指定 `item_ids` 时可以重做已完成项（图片或语音旧文件会先失效）。

### 流式与恢复

- 流式不是长 HTTP 请求等待：创建/生成本身立即返回（202），由数据库队列执行上游调用。
- 前端订阅 `GET /api/v1/creative-runs/{run}/events?after={seq}`（Bearer Token 的 fetch SSE，跨域可用）。
- 服务端先用 `after` 重放未消费事件，之后持续等待新事件；每 15 秒发一条注释心跳，最长保持 300 秒。
- 任务只在 `queued / planning / generating` 时保持流；到 `planned` 就结束连接，等用户下一次触发，不会挂住。
- 前端每次收到事件都拉一次 `GET /creative-runs/{run}` 快照；断线重连使用最后 `seq`，刷新页面直接读快照，不依赖浏览器内存。
- 取消请求只把状态置为 `cancelled`，已在途的上游调用无法强杀；后续排队 Job 会跳过。

### 计费

- 导演模型（分镜、漫画、配音脚本）按现有对话模型 token 价格与真实 usage 结算，purpose=`creative_plan`。
- 每个生图子项按现有图片模型每张价格结算，purpose=`creative_image`。
- 每个配音片段按现有 TTS 实际时长规则结算，purpose=`creative_voice`。
- 子项失败会释放本次在途计费记录；已生成的其它子项不回滚。
- 任务重试为新的计费请求；已完成子项没有指定重做时不会被再次派发。

## 主要接口

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| GET/POST | `/api/v1/outfits` | 服装库列表 / 新建 |
| PUT/DELETE | `/api/v1/outfits/{id}` | 编辑 / 软删除服装 |
| GET/PUT | `/api/v1/chats/{chat}/outfit` | 当前对话穿搭 |
| GET/PUT | `/api/v1/characters/{character}/voice` | 角色音色与旁白音色绑定 |
| POST | `/api/v1/chats/{chat}/messages/{message}/creative-runs` | 创建计划，`type=storyboard/manga/voice` |
| GET | `/api/v1/creative-runs?message_id=&session_id=&type=` | 某条消息的最近运行列表 |
| GET | `/api/v1/creative-runs/{run}` | 运行及子项快照 |
| POST | `/api/v1/creative-runs/{run}/generate` | 全部未完成子项，或 `item_ids` 指定子项 |
| PATCH | `/api/v1/creative-items/{item}` | 修改标题、提示词、负面词、台词、气泡对白；图片提示词变化会让旧图失效 |
| POST | `/api/v1/creative-runs/{run}/cancel` | 取消尚未完成的任务 |
| GET | `/api/v1/creative-runs/{run}/events` | SSE 事件流，`after` 为最后已收 `seq` |

所有资源都按当前登录用户过滤；访问别人的运行、服装或对话返回 404/422，不会泄露内容。

## 运行要求

1. 执行新迁移：`php artisan migrate --force`（`2026_12_29_000001_create_creative_workspace_tables`，另修复了旧热度列迁移在 SQLite 测试库的兼容性）。
2. 生产队列保持 `QUEUE_CONNECTION=database`，并确保现有 `queue-worker.php` 定时任务在运行。
3. 数据库队列 `retry_after` 必须大于 Job timeout（默认已调为 300 秒；Job 超时 110 秒，现有 worker 超时 120 秒）。如生产 `.env` 显式写了旧的 `DB_QUEUE_RETRY_AFTER=90`，请改为 `300`。
4. 使用当前已启用的对话/图片/TTS 模型连接与后台价格；没有启用价格时沿用原有计费错误提示。
5. 尾部定时任务如仍使用旧 worker 脚本：无需新增进程，现有 `queue-worker.php` 已会消费新 Job。

## 当前实现的边界

- 漫画第一版是「每格独立生成 + 页面固定两列排版 + 文本气泡叠加」，不是 NovelAI V5 整页原生绘字；未实现气泡拖拽定位。
- 分镜/漫画的提示词编译器面向当前 MiniMax 自然语言模型，未接入 NovelAI 专用权重/坐标协议。
- 配音是逐台词片段合成，播放器可逐段播放；未做整条混音、背景音乐或环境拟音。
- 生成的图片/音频沿用现有公开只读 UUID 媒体路由；未另建私有签名存储。

## 验证

```bash
# 后端（PHP 8.3）
php artisan test

# 前端（如本机 esbuild.exe 被 D 盘策略拦截，设置 ESBUILD_BINARY_PATH 后构建）
npm run build
```

`tests/Feature/CreativeStudioTest.php` 覆盖：服装库与用户隔离、服装标签进入对话状态、分镜计划、逐个生图、提示词编辑导致旧图失效、SSE 从指定序号续收、漫画分页对白解析、角色音色绑定与逐段语音生成。
