# 角色卡批量上传脚本

脚本位置：`scripts/import-character-cards.mjs`（Node.js 20+，仅使用内置 `fetch` / `FormData` / `fs`，无需安装依赖）。

## 功能

- 扫描目录中所有 `.png` / `.json` 角色卡，按同名文件配对；
- 优先上传 PNG（后端读取内嵌角色卡元数据，并把原图保存为头像 / 封面）；
- PNG 超过 `--max-png-mb`（默认 7.5MB，线上 Web 上传上限约 8MB）或 PNG 未被服务端接收时，自动改用同名 JSON 导入内容，并用本机 Python + Pillow 把原 PNG 压缩为 JPEG 后补传为头像 / 封面；
- 默认调用 `POST /api/v1/characters/import` 导入，再设置 `visibility=public` 并调用发布接口上架；
- 支持并发上传、失败重试、断点续传：进度写入 `~/.tutubang-character-import/<hash>.json`，重复运行会跳过已完成卡片；
- 导入失败、发布失败都会记录到状态文件，可修正后再次运行同一命令重试；
- 支持 `--dry-run` 预扫描、`--limit N` 试传、`--only 关键词`、`--no-publish` 仅导入草稿。

## 使用

PowerShell：

```powershell
$env:CHARACTER_IMPORT_EMAIL = 'admin@xiangcao.local'
$env:CHARACTER_IMPORT_PASSWORD = '你的管理员密码'

# 只扫描，不上传
node scripts/import-character-cards.mjs --dir "D:\doubao_workspace\SillyTavern\角色卡\chub-zh" --dry-run

# 先试传 1 张
node scripts/import-character-cards.mjs --dir "D:\doubao_workspace\SillyTavern\角色卡\chub-zh" --limit 1

# 全量上传（默认并发 2，可按服务器情况调为 3）
node scripts/import-character-cards.mjs --dir "D:\doubao_workspace\SillyTavern\角色卡\chub-zh" --concurrency 3

# 只导入为私密草稿，不发布
node scripts/import-character-cards.mjs --dir "D:\doubao_workspace\SillyTavern\角色卡\chub-zh" --no-publish
```

也可直接传参：`--email <邮箱> --password <密码>` 或 `--token <Sanctum token>`。默认后端为线上 `/api/v1`，可用 `--base-url` 覆盖。封面压缩默认调用 PATH 中的 `python`（需要 Pillow），也可用环境变量 `CHARACTER_IMPORT_PYTHON` 指定 Python 路径。

其他参数见 `node scripts/import-character-cards.mjs --help`。

## 说明

- 默认上传目标为线上后端 `https://able-lightslategray-grasshopper-79.hostingersite.com/api/v1`；
- 后端角色卡导入接口 Laravel 校验上限已调整为 64MB；但线上 Web 实际请求约 8MB 就会拒绝，所以脚本对超过 7.5MB 的 PNG 使用「JSON 导入内容 + 压缩封面」回退，仍可保留卡片内容和头像；
- 状态文件只保存角色 id、文件名、结果和错误，不保存密码或 token。
