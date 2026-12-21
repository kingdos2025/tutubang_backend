# 角色卡平台分类与卡结构分级（V1 / V2 / V3）

## 为什么拆分数据结构

现有 `characters.tags_raw`（JSON）与 `tags` / `character_tag` 是「自由标签」：
导入时只保存原始标签文本，不适合大厅入口的受控筛选，也不能记录分类来源与置信度；
按标签筛选如果查 JSON 或 `LIKE`，数据量上涨后会全表扫描。

因此拆成三层：

1. **原始自由标签**：`characters.tags_raw` 保留导入原文，供展示 / 导出 / 审计；不参与平台分类筛选。
2. **平台受控词表**：`taxonomy_terms`（形式 / 世界 / 关系 / 调性 / 标记 + 显示名 + 判据 + 排序），与 `tags` 完全分离；
3. **角色卡分类关联**：`character_taxonomy_term` 多对多 pivot，记录 `source(ai/manual)`、`confidence`、`model`、`classified_at`。
4. **角色卡规范化字段**：
   - `card_level`：`V1 / V2 / V3`（由原始 `spec` / `spec_version` 推导并回填，原字段保留兼容导入导出）；
   - `taxonomy_status`：`pending / classified / failed`，用于批量脚本断点续跑与失败重试；
   - `taxonomy_model / taxonomy_version / taxonomy_classified_at / taxonomy_error`：模型与版本追踪。

## 增长与读取压力设计

- 分类筛选走 `taxonomy_terms(slug)` → `character_taxonomy_term(taxonomy_term_id, character_id)` 反向复合索引 → `characters` 主键回表；过滤字段不进 JSON。
- `characters.hot_score` 为 **STORED 生成列**：`likes_count + chats_count + favorites_count`，随计数器自动更新，口径与原热度排序一致。
- 复合索引：
  - `characters_status_visibility_hot_idx (status, visibility, hot_score, id)`：已上线列表按热度排序；
  - `characters_status_visibility_published_idx (status, visibility, published_at, id)`：最新发布排序；
  - `characters_level_listing_idx (card_level, status, visibility, hot_score)`：按结构分级 + 热度筛选；
  - `characters_taxonomy_status_idx (taxonomy_status, id)`：批量任务只捞待处理 / 失败卡片。
- 平台分类固定为 30 个词条，词表接口带缓存；卡片列表只 eager-load 分类关联，避免 N+1。
- 关键词仍是过渡方案；卡片 / 用户量继续上涨后，建议将名称与攻略搜索升级为 ngram FULLTEXT（或外部搜索服务），列表翻到很深页码时改 keyset/cursor 分页。

## 分类规则

- `form`（形式）**必选且仅选 1 个**：`novel` 小说、`solo` 单聊、`ensemble` 群像、`open_world` 大世界、`simulator` 模拟器；
- 其余分类合计最多再选 **2 个**，总分类数最多 **3 个**；
- `world`：`urban` 都市、`workplace` 职场、`campus` 校园、`ancient` 古风、`fantasy` 奇幻、`time_travel` 穿越、`apocalypse` 末世、`sci_fi` 科幻、`mystery` 悬疑；
- `relationship`：`family` 家庭、`pure_love` 纯爱、`discipline` 调教、`harem` 后宫、`love_rivals` 修罗场、`ntr` NTR；
- `tone`：`development` 养成、`comedy` 搞笑；
- `mark`：`fanwork` 同人、`female_oriented` 女性向。

词表、判据与版本号在 `config/character_taxonomy.php`。

## API

公开只读：

- `GET /api/v1/public/taxonomy`：分类分组、slug、显示名、判据、`max_terms`；
- `GET /api/v1/public/characters` 新增参数：
  - `form=simulator`、`world=urban,campus`、`relationship=pure_love`、`tone=comedy`、`mark=female_oriented`：同维度多值 OR，不同维度 AND；
  - `taxonomy=urban,female_oriented`：多个 slug 同时具备（AND，最多 5 个）；
  - `card_level=V1,V2,V3`：按卡结构分级筛选；
  - `sort=hot`（或 `popular`）：按 `hot_score` 索引热度排序；
  - 返回的 `PublicCharacterResource` 包含 `card_level`、`hot_score`、`taxonomy_terms`；
  - 原有 `tags` / `tag` 仍代表自由标签，互不污染。

管理员：

- `GET /api/v1/admin/taxonomy/terms`：读取词表；
- `PUT /api/v1/admin/characters/{id}/taxonomy`：手工设置 `{ "term_slugs": ["solo","urban","pure_love"] }`；
- `POST /api/v1/admin/characters/{id}/classify-taxonomy`：调用当前启用的 chat 模型连接分析单张卡，body `{ "force": false }`；已分类默认复用。

## 批量分类脚本

`scripts/classify-character-taxonomy.mjs`（Node.js 20+，仅内置模块）。模型调用在后端完成，使用线上已启用的 chat 连接与密钥，本地脚本不保存 API Key。

```powershell
$env:CHARACTER_CLASSIFY_EMAIL = 'admin@xiangcao.local'
$env:CHARACTER_CLASSIFY_PASSWORD = '管理员密码'

# 只统计，不调用 AI
node scripts/classify-character-taxonomy.mjs --dry-run

# 先试 2 张
node scripts/classify-character-taxonomy.mjs --limit 2 --concurrency 1

# 全量并发分类（默认只处理 published + public）
node scripts/classify-character-taxonomy.mjs --concurrency 4

# 词表升级后重新分析全部
node scripts/classify-character-taxonomy.mjs --force --concurrency 4
```

脚本默认只处理已上线卡片，`--all` 可包含草稿 / 非公开卡；`--only 名称或ID` 可局部处理；进度写入 `~/.tutubang-character-taxonomy/<hash>.json`，重复运行跳过已分类、只重试失败项；`--limit`、`--retries`、`--state` 可调。

## AI 游玩攻略生成（同一脚本）

脚本同时支持为线上角色卡生成面向玩家的 `play_guide`（发现页角色卡、对话页「游玩攻略」），规则在 `config/character_play_guide.php`，不会读取或改写角色提示词字段。

- 后端生成接口：`POST /api/v1/admin/characters/{id}/generate-play-guide`，body `{ "force": false }`；
- 已有攻略默认复用；`force=true` 可重新生成；
- 新增状态列：`play_guide_status`（`pending / ready / manual / failed`）、`play_guide_version`、`play_guide_model`、`play_guide_generated_at`、`play_guide_error`；
- 作者/管理员手工编辑 `play_guide` 会自动记为 `manual`，AI 生成成功后为 `ready` 并记录模型与版本；
- 列表索引 `(play_guide_status, id)`，公开接口仍只返回安全的 `play_guide` 正文，不暴露提示词。

脚本任务参数：

- `--tasks all`（默认）：补齐未分类的平台标签 + 未生成攻略的卡片；
- `--tasks taxonomy`：只做平台分类；
- `--tasks guide`：只生成游玩攻略；
- `--force-guide`：只强制重写已有攻略；
- `--force`：分类与攻略都强制重跑。

```powershell
node scripts/classify-character-taxonomy.mjs --dry-run
node scripts/classify-character-taxonomy.mjs --tasks guide --limit 2 --concurrency 1
node scripts/classify-character-taxonomy.mjs --tasks guide --concurrency 3
node scripts/classify-character-taxonomy.mjs --concurrency 3
```
