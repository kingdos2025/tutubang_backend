#!/usr/bin/env node
/**
 * 批量上传角色卡到线上后端（支持断点续传、失败重试、自动发布）。
 *
 * 目录约定：同一角色卡通常有同名的 .png 与 .json。
 * - 优先上传 .png（后端会读取内嵌角色卡数据，并把原 PNG 保存为头像 / 封面）；
 * - PNG 缺失、损坏或超过 --max-png-mb 时，自动改用同名 .json 导入内容，并把 PNG 压缩为封面后上传；
 * - 默认导入后把 visibility 设为 public 并调用发布接口上架；
 * - 使用 --no-publish（或 --draft）只导入为私密草稿。
 *
 * 用法（PowerShell）：
 *   $env:CHARACTER_IMPORT_EMAIL = 'admin@example.com'
 *   $env:CHARACTER_IMPORT_PASSWORD = 'your-password'
 *   node scripts/import-character-cards.mjs --dir "D:\path\to\cards"
 *
 * 常用参数：
 *   --dir <路径>             角色卡目录（也可作为第一个位置参数传入）
 *   --base-url <URL>         后端 API 根地址，默认线上 /api/v1
 *   --email / --password     管理员账号；也可用环境变量 CHARACTER_IMPORT_EMAIL / CHARACTER_IMPORT_PASSWORD
 *   --token <token>          直接使用已有 Sanctum token（环境变量 CHARACTER_IMPORT_TOKEN）
 *   --dry-run                只扫描目录、展示计划，不登录也不上传
 *   --limit <N>              本次只处理前 N 张（用于先试传少量）
 *   --only <关键词>          只处理文件名包含关键词的角色卡
 *   --concurrency <N>        并发上传数，默认 2
 *   --no-publish / --draft   只导入，不公开、不发布
 *   --visibility <值>        public（默认）/ unlisted / private
 *   --grade <R|SR|SSR|UR>    发布时同时写入卡片评级（可选）
 *   --state <文件>           断点续传状态文件，默认保存在用户目录 ~/.tutubang-character-import/
 *   --force                  忽略已完成记录重新上传（可能产生重复卡片，谨慎使用）
 *   --help                   显示帮助
 */

import fs from 'node:fs'
import fsp from 'node:fs/promises'
import path from 'node:path'
import os from 'node:os'
import crypto from 'node:crypto'
import { parseArgs } from 'node:util'
import { spawnSync } from 'node:child_process'

const DEFAULT_BASE_URL =
  process.env.CHARACTER_IMPORT_BASE_URL ||
  'https://able-lightslategray-grasshopper-79.hostingersite.com/api/v1'
const DEFAULT_DIR =
  process.env.CHARACTER_IMPORT_DIR || 'D:\\doubao_workspace\\SillyTavern\\角色卡\\chub-zh'

const HELP = `批量上传角色卡到线上后端

用法：
  node scripts/import-character-cards.mjs --dir "<角色卡目录>" [选项]

必填认证（二选一）：
  --email <邮箱> --password <密码>
  或设置环境变量 CHARACTER_IMPORT_EMAIL / CHARACTER_IMPORT_PASSWORD
  --token <Sanctum token> 或环境变量 CHARACTER_IMPORT_TOKEN

选项：
  --dir <路径>            角色卡目录（默认：${DEFAULT_DIR}）
  --base-url <URL>        API 根地址（默认线上：${DEFAULT_BASE_URL}）
  --dry-run               只扫描目录，不上传
  --limit <N>             只处理前 N 张
  --only <关键词>         只处理文件名包含关键词的卡
  --concurrency <N>       并发数（默认 2，建议 2–3）
  --no-publish / --draft  只导入为私密草稿，不公开上架
  --visibility <值>       public（默认）/ unlisted / private
  --grade <值>            可选：R / SR / SSR / UR
  --max-png-mb <N>        超过该大小的 PNG 改用 JSON + 压缩封面（默认 7.5）
  --state <文件>          断点续传状态文件路径
  --force                 忽略已完成记录重新上传（可能重复，谨慎）
  --help                  显示帮助

示例：
  node scripts/import-character-cards.mjs --dir "D:\\cards" --dry-run
  node scripts/import-character-cards.mjs --dir "D:\\cards" --limit 3
  node scripts/import-character-cards.mjs --dir "D:\\cards" --concurrency 3
  node scripts/import-character-cards.mjs --dir "D:\\cards" --no-publish
`

let cli
try {
  cli = parseArgs({
    allowPositionals: true,
    options: {
      dir: { type: 'string' },
      'base-url': { type: 'string' },
      email: { type: 'string' },
      password: { type: 'string' },
      token: { type: 'string' },
      'dry-run': { type: 'boolean', default: false },
      limit: { type: 'string' },
      only: { type: 'string' },
      concurrency: { type: 'string', default: '2' },
      'no-publish': { type: 'boolean', default: false },
      draft: { type: 'boolean', default: false },
      visibility: { type: 'string', default: 'public' },
      grade: { type: 'string' },
      'max-png-mb': { type: 'string', default: '7.5' },
      state: { type: 'string' },
      force: { type: 'boolean', default: false },
      help: { type: 'boolean', default: false },
    },
  })
} catch (error) {
  console.error(`参数错误：${error.message}\n\n${HELP}`)
  process.exit(2)
}

const values = cli.values
if (values.help) {
  console.log(HELP)
  process.exit(0)
}

const baseUrl = String(values['base-url'] || DEFAULT_BASE_URL).replace(/\/+$/, '')
const dir = path.resolve(String(cli.positionals[0] || values.dir || DEFAULT_DIR))
const dryRun = Boolean(values['dry-run'])
const noPublish = Boolean(values['no-publish'] || values.draft)
const force = Boolean(values.force)
const visibility = String(values.visibility || 'public')
const grade = values.grade ? String(values.grade).toUpperCase() : ''
const concurrency = Math.max(1, Math.min(8, Number.parseInt(values.concurrency || '2', 10) || 2))
const maxPngBytes = Math.max(1, Number(values['max-png-mb'] || 7.5)) * 1024 * 1024
const timeoutMs = 300_000

if (!['public', 'unlisted', 'private'].includes(visibility)) {
  console.error('--visibility 只能是 public / unlisted / private')
  process.exit(2)
}
if (grade && !['R', 'SR', 'SSR', 'UR'].includes(grade)) {
  console.error('--grade 只能是 R / SR / SSR / UR')
  process.exit(2)
}
if (!fs.existsSync(dir) || !fs.statSync(dir).isDirectory()) {
  console.error(`角色卡目录不存在或不是目录：${dir}`)
  process.exit(2)
}

const stateDir = path.join(os.homedir(), '.tutubang-character-import')
const stateHash = crypto
  .createHash('sha1')
  .update(`${dir}|${baseUrl}`)
  .digest('hex')
  .slice(0, 12)
const stateFile = path.resolve(values.state || path.join(stateDir, `${stateHash}.json`))

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))
const nowIso = () => new Date().toISOString()
const mb = (bytes) => `${(bytes / 1024 / 1024).toFixed(2)} MB`

function loadState() {
  try {
    if (!fs.existsSync(stateFile)) return { version: 1, baseUrl, sourceDir: dir, items: {} }
    const parsed = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
    if (!parsed || typeof parsed !== 'object' || !parsed.items) {
      throw new Error('状态文件格式不正确')
    }
    return parsed
  } catch (error) {
    console.error(`读取状态文件失败（${stateFile}）：${error.message}`)
    console.error('请修复或删除该状态文件后重试；直接忽略可能导致重复上传。')
    process.exit(2)
  }
}

function saveState(state) {
  fs.mkdirSync(path.dirname(stateFile), { recursive: true })
  state.updatedAt = nowIso()
  const tmp = `${stateFile}.${process.pid}.tmp`
  fs.writeFileSync(tmp, JSON.stringify(state, null, 2))
  fs.renameSync(tmp, stateFile)
}

function looksLikePng(filePath) {
  let fd
  try {
    fd = fs.openSync(filePath, 'r')
    const head = Buffer.alloc(8)
    const n = fs.readSync(fd, head, 0, 8, 0)
    return n === 8 && head.equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))
  } catch {
    return false
  } finally {
    if (fd !== undefined) fs.closeSync(fd)
  }
}

function readLocalCard(jsonPath) {
  try {
    const raw = fs.readFileSync(jsonPath, 'utf8').replace(/^\uFEFF/, '')
    const parsed = JSON.parse(raw)
    const payload = parsed?.data && typeof parsed.data === 'object' ? parsed.data : parsed
    return {
      name: typeof payload?.name === 'string' ? payload.name.trim() : '',
      tags: Array.isArray(payload?.tags) ? payload.tags.length : 0,
      hasBook: Boolean(payload?.character_book?.entries?.length),
    }
  } catch {
    return null
  }
}

function discoverCandidates() {
  const entries = fs.readdirSync(dir, { withFileTypes: true }).filter((entry) => entry.isFile())
  const byBase = new Map()
  for (const entry of entries) {
    const ext = path.extname(entry.name).toLowerCase()
    if (ext !== '.png' && ext !== '.json') continue
    const base = entry.name.slice(0, -ext.length)
    const current = byBase.get(base) || { base }
    if (ext === '.png') current.png = entry.name
    else current.json = entry.name
    byBase.set(base, current)
  }

  const candidates = []
  for (const item of [...byBase.values()].sort((a, b) => a.base.localeCompare(b.base, 'zh-CN'))) {
    if (values.only && !`${item.base} ${item.png || ''} ${item.json || ''}`.toLowerCase().includes(String(values.only).toLowerCase())) {
      continue
    }
    const pngPath = item.png ? path.join(dir, item.png) : ''
    const jsonPath = item.json ? path.join(dir, item.json) : ''
    const pngStat = pngPath && fs.existsSync(pngPath) ? fs.statSync(pngPath) : null
    const jsonStat = jsonPath && fs.existsSync(jsonPath) ? fs.statSync(jsonPath) : null
    const local = jsonPath ? readLocalCard(jsonPath) : null

    let uploadPath = ''
    let format = ''
    let reason = ''
    if (pngPath && pngStat && pngStat.size <= maxPngBytes && looksLikePng(pngPath)) {
      uploadPath = pngPath
      format = 'png'
    } else if (jsonPath && jsonStat && local) {
      uploadPath = jsonPath
      format = 'json'
      reason = pngStat ? `PNG ${pngStat.size > maxPngBytes ? '超过大小上限' : '不是有效 PNG'}，改用 JSON` : '缺少 PNG，使用 JSON'
    }

    candidates.push({
      base: item.base,
      key: item.base,
      pngPath,
      jsonPath,
      uploadPath,
      uploadFile: uploadPath ? path.basename(uploadPath) : '',
      format,
      reason,
      size: uploadPath ? fs.statSync(uploadPath).size : 0,
      pngSize: pngStat?.size || 0,
      localName: local?.name || item.base,
      localTags: local?.tags || 0,
      localHasBook: Boolean(local?.hasBook),
      error: uploadPath ? '' : '没有可上传的 PNG/JSON（JSON 无法解析或文件缺失）',
    })
  }
  return candidates
}

class ApiError extends Error {
  constructor(status, message, details) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.details = details
  }
}

async function api(pathname, options = {}) {
  const {
    method = 'GET',
    body,
    token,
    retries = 3,
    retryNetwork = true,
    timeout = 60_000,
    label = pathname,
  } = options
  const url = `${baseUrl}${pathname}`
  const isJsonString = typeof body === 'string'
  let lastError
  for (let attempt = 1; attempt <= retries; attempt++) {
    try {
      const headers = { Accept: 'application/json' }
      if (token) headers.Authorization = `Bearer ${token}`
      if (isJsonString) headers['Content-Type'] = 'application/json'
      const response = await fetch(url, {
        method,
        headers,
        body,
        signal: AbortSignal.timeout(timeout),
      })
      const text = await response.text()
      let json = null
      try {
        json = text ? JSON.parse(text) : {}
      } catch {
        // 非 JSON 响应按 HTTP 错误处理
      }
      if (response.ok && json?.success !== false) {
        return json || {}
      }
      const message =
        json?.message ||
        json?.errors?.file?.[0] ||
        json?.errors?.email?.[0] ||
        `HTTP ${response.status}`
      const err = new ApiError(response.status, String(message), json?.errors || null)
      const retryableStatus = response.status === 408 || response.status === 429 || response.status >= 500
      if (retryableStatus && attempt < retries) {
        lastError = err
        const waitMs = Math.min(20_000, 800 * 2 ** (attempt - 1))
        console.warn(`  ↻ ${label} HTTP ${response.status}，${waitMs}ms 后重试（${attempt}/${retries}）`)
        await sleep(waitMs)
        continue
      }
      throw err
    } catch (error) {
      if (error instanceof ApiError) throw error
      lastError = error
      if (retryNetwork && attempt < retries) {
        const waitMs = Math.min(20_000, 800 * 2 ** (attempt - 1))
        console.warn(`  ↻ ${label} 网络错误，${waitMs}ms 后重试（${attempt}/${retries}）：${error.message}`)
        await sleep(waitMs)
        continue
      }
      const reason = error?.name === 'TimeoutError' ? `请求超时（${Math.round(timeout / 1000)}s）` : error?.message || String(error)
      throw new Error(`${label} 失败：${reason}`)
    }
  }
  throw lastError instanceof ApiError ? lastError : new Error(`${label} 失败：${lastError?.message || '未知错误'}`)
}

async function login() {
  if (values.token || process.env.CHARACTER_IMPORT_TOKEN) {
    return String(values.token || process.env.CHARACTER_IMPORT_TOKEN).trim()
  }
  const email = String(values.email || process.env.CHARACTER_IMPORT_EMAIL || '').trim()
  const password = String(values.password || process.env.CHARACTER_IMPORT_PASSWORD || '')
  if (!email || !password) {
    throw new Error('缺少登录凭据：请传 --email/--password，或设置 CHARACTER_IMPORT_EMAIL / CHARACTER_IMPORT_PASSWORD')
  }
  const result = await api('/auth/login', {
    method: 'POST',
    body: JSON.stringify({ email, password }),
    label: '登录',
    retries: 3,
  })
  const token = result?.data?.token
  if (!token) throw new Error('登录响应中没有 token')
  const user = result?.data?.user
  console.log(`已登录：${user?.name || user?.email || email}${user?.role ? `（${user.role}）` : ''}`)
  return token
}

async function importCard(candidate, token) {
  const buffer = await fsp.readFile(candidate.uploadPath)
  const form = new FormData()
  const mime = candidate.format === 'png' ? 'image/png' : 'application/json'
  form.append('file', new Blob([buffer], { type: mime }), candidate.uploadFile)
  return api('/characters/import', {
    method: 'POST',
    body: form,
    token,
    retries: 2,
    retryNetwork: false,
    timeout: timeoutMs,
    label: `上传 ${candidate.uploadFile}`,
  })
}

const COVER_PYTHON = [
  'import os, sys',
  'from PIL import Image',
  'Image.MAX_IMAGE_PIXELS = None',
  'src, dst = sys.argv[1], sys.argv[2]',
  'im = Image.open(src)',
  "if im.mode in ('RGBA', 'LA', 'P'):",
  "    im = im.convert('RGBA')",
  "    bg = Image.new('RGB', im.size, (15, 12, 26))",
  '    bg.paste(im, mask=im.split()[-1])',
  '    im = bg',
  'else:',
  "    im = im.convert('RGB')",
  'for side in (1600, 1280, 1024, 800):',
  '    cur = im.copy()',
  '    cur.thumbnail((side, side), Image.Resampling.LANCZOS)',
  '    for q in (88, 80, 72, 64, 56):',
  "        cur.save(dst, 'JPEG', quality=q, optimize=True, progressive=True)",
  '        if os.path.getsize(dst) <= 7 * 1024 * 1024:',
  '            sys.exit(0)',
  'sys.exit(2)',
].join('\n')

/** 把原始 PNG 角色卡压缩为 JPEG 封面（通过 Pillow），用于 JSON 回退导入后补上传头像/封面 */
async function uploadCompressedCover(candidate, token) {
  if (!candidate.pngPath || !fs.existsSync(candidate.pngPath)) return null
  const python = process.env.CHARACTER_IMPORT_PYTHON || 'python'
  const tmpFile = path.join(os.tmpdir(), `tutubang-cover-${crypto.randomUUID()}.jpg`)
  try {
    const compressed = spawnSync(python, ['-c', COVER_PYTHON, candidate.pngPath, tmpFile], {
      encoding: 'utf8',
      timeout: 120_000,
      maxBuffer: 4 * 1024 * 1024,
    })
    if (compressed.error) {
      throw new Error(`无法调用 Python/Pillow 压缩封面：${compressed.error.message}`)
    }
    if (compressed.status !== 0 || !fs.existsSync(tmpFile)) {
      const detail = (compressed.stderr || compressed.stdout || '').trim().split('\n').slice(-2).join(' ')
      throw new Error(`封面压缩失败${detail ? `：${detail}` : ''}`)
    }
    const buffer = await fsp.readFile(tmpFile)
    const form = new FormData()
    form.append('scope', 'characters')
    form.append('file', new Blob([buffer], { type: 'image/jpeg' }), `${candidate.base}.jpg`)
    const result = await api('/admin/uploads/image', {
      method: 'POST',
      body: form,
      token,
      retries: 3,
      retryNetwork: true,
      timeout: 120_000,
      label: `上传封面 ${candidate.localName}`,
    })
    const url = result?.data?.url
    if (!url) throw new Error('封面上传响应中没有 URL')
    return url
  } finally {
    await fsp.unlink(tmpFile).catch(() => {})
  }
}

async function runPool(items, limit, worker) {
  let next = 0
  let active = 0
  await new Promise((resolve, reject) => {
    const start = () => {
      while (active < limit && next < items.length) {
        const index = next++
        active++
        Promise.resolve()
          .then(() => worker(items[index], index))
          .catch(reject)
          .finally(() => {
            active--
            if (next >= items.length && active === 0) resolve()
            else start()
          })
      }
      if (items.length === 0) resolve()
    }
    start()
  })
}

async function main() {
  console.log(`角色卡目录：${dir}`)
  console.log(`后端 API：${baseUrl}`)
  console.log(`状态文件：${stateFile}`)
  const allCandidates = discoverCandidates()
  const state = loadState()
  const limit = values.limit ? Math.max(1, Number.parseInt(values.limit, 10) || 0) : 0
  const candidates = limit ? allCandidates.slice(0, limit) : allCandidates

  if (dryRun) {
    const byFormat = candidates.reduce((acc, item) => {
      const key = item.format || 'invalid'
      acc[key] = (acc[key] || 0) + 1
      return acc
    }, {})
    const totalBytes = candidates.reduce((sum, item) => sum + item.size, 0)
    const done = candidates.filter((item) => state.items[item.key]?.status === 'done').length
    const imported = candidates.filter((item) => state.items[item.key]?.characterId && state.items[item.key]?.status !== 'done').length
    const invalid = candidates.filter((item) => item.error)
    console.log(`\n扫描到 ${candidates.length} 张角色卡（全部目录 ${allCandidates.length} 张）`)
    console.log(`上传格式：PNG ${byFormat.png || 0} 张，JSON 回退 ${byFormat.json || 0} 张；上传总体积 ${mb(totalBytes)}`)
    console.log(`状态：已完成 ${done} 张，已导入待发布 ${imported} 张，待处理 ${candidates.length - done - imported} 张`)
    const jsonFallback = candidates.filter((item) => item.format === 'json')
    if (jsonFallback.length) {
      console.log('\nJSON 回退：')
      for (const item of jsonFallback.slice(0, 20)) console.log(`  - ${item.base}（${item.reason}）`)
      if (jsonFallback.length > 20) console.log(`  ... 另有 ${jsonFallback.length - 20} 张`)
    }
    if (invalid.length) {
      console.log('\n无法处理：')
      for (const item of invalid.slice(0, 20)) console.log(`  - ${item.base}：${item.error}`)
      if (invalid.length > 20) console.log(`  ... 另有 ${invalid.length - 20} 张`)
    }
    console.log('\n前 5 张示例：')
    for (const item of candidates.slice(0, 5)) {
      console.log(`  - ${item.uploadFile || '(无)'} → ${item.localName}（${item.format || '无效'}，${item.size ? mb(item.size) : '-'}）`)
    }
    console.log('\n这是 --dry-run，未登录、未上传。')
    return
  }

  const token = await login()
  console.log(`开始处理 ${candidates.length} 张角色卡，并发 ${concurrency}，${noPublish ? '仅导入为草稿' : `导入后发布（visibility=${visibility}）`}`)

  const stats = { imported: 0, published: 0, skipped: 0, failed: 0 }
  const failures = []
  let processed = 0

  const worker = async (candidate) => {
    const seq = ++processed
    const prefix = `[${seq}/${candidates.length}]`
    let record = state.items[candidate.key]

    const needsPublish = record?.status === 'done' && record?.published === false && !noPublish && !force
    if (record?.status === 'done' && !force && !needsPublish) {
      stats.skipped++
      if (stats.skipped <= 10 || stats.skipped % 50 === 0) {
        console.log(`${prefix} 跳过已完成：${candidate.localName}（#${record.characterId}）`)
      }
      return
    }
    if (!candidate.uploadPath) {
      record = { ...(record || {}), status: 'failed', error: candidate.error, attempts: (record?.attempts || 0) + 1, updatedAt: nowIso() }
      state.items[candidate.key] = record
      saveState(state)
      stats.failed++
      failures.push({ base: candidate.key, name: candidate.localName, error: candidate.error })
      console.error(`${prefix} 跳过无效卡：${candidate.base}：${candidate.error}`)
      return
    }

    let characterId = force ? null : record?.characterId || null
    let characterName = record?.name || candidate.localName

    if (!characterId) {
      console.log(`${prefix} 上传 ${candidate.format.toUpperCase()}：${candidate.localName}（${mb(candidate.size)}）`)
      let uploadCandidate = candidate
      try {
        let result
        try {
          result = await importCard(uploadCandidate, token)
        } catch (error) {
          const missingFile =
            error instanceof ApiError &&
            error.status === 422 &&
            /content field is required|file is not present/i.test(error.message)
          if (uploadCandidate.format === 'png' && missingFile && uploadCandidate.jsonPath && fs.existsSync(uploadCandidate.jsonPath)) {
            console.warn(`${prefix} PNG 未被服务端接收，自动改用 JSON + 压缩封面重试：${candidate.localName}`)
            uploadCandidate = {
              ...uploadCandidate,
              format: 'json',
              uploadPath: uploadCandidate.jsonPath,
              uploadFile: path.basename(uploadCandidate.jsonPath),
              size: fs.statSync(uploadCandidate.jsonPath).size,
              reason: 'PNG 未被服务端接收，自动回退 JSON',
            }
            result = await importCard(uploadCandidate, token)
          } else {
            throw error
          }
        }
        const character = result?.data
        if (!character?.id) throw new Error('导入响应中没有角色 id')
        characterId = character.id
        characterName = character.name || characterName
        record = {
          status: 'imported',
          characterId,
          name: characterName,
          sourceFile: uploadCandidate.uploadFile,
          format: uploadCandidate.format,
          size: uploadCandidate.size,
          avatarUrl: character.avatar_url || null,
          importedAt: nowIso(),
          attempts: (record?.attempts || 0) + 1,
        }
        state.items[candidate.key] = record
        saveState(state)
        stats.imported++
        console.log(`${prefix} 已导入 #${characterId}：${characterName}${result?.message ? `（${result.message}）` : ''}`)
      } catch (error) {
        record = { ...(record || {}), status: 'failed', error: error.message, attempts: (record?.attempts || 0) + 1, updatedAt: nowIso() }
        state.items[candidate.key] = record
        saveState(state)
        stats.failed++
        failures.push({ base: candidate.key, name: candidate.localName, error: error.message })
        console.error(`${prefix} 导入失败：${candidate.localName}：${error.message}`)
        return
      }

      // JSON 回退时（大型 PNG / PNG 上传失败），把原始 PNG 压缩成 JPEG 作为头像和封面补传
      if (uploadCandidate.format === 'json' && candidate.pngPath && fs.existsSync(candidate.pngPath)) {
        try {
          const coverUrl = await uploadCompressedCover(candidate, token)
          if (coverUrl) {
            record = { ...record, coverUrl, coverError: null }
            state.items[candidate.key] = record
            saveState(state)
            console.log(`${prefix} 已补传压缩封面 #${characterId}：${characterName}`)
          }
        } catch (error) {
          record = { ...record, coverError: error.message }
          state.items[candidate.key] = record
          saveState(state)
          console.warn(`${prefix} 封面处理失败（卡片内容已导入，将使用默认封面）#${characterId}：${error.message}`)
        }
      }
    } else {
      console.log(`${prefix} 续传 #${characterId}：${characterName}`)
    }

    if (noPublish) {
      if (record?.coverUrl) {
        try {
          await api(`/characters/${characterId}`, {
            method: 'PATCH',
            token,
            body: JSON.stringify({ avatar_url: record.coverUrl, cover_url: record.coverUrl }),
            label: `设置角色封面 #${characterId}`,
          })
        } catch (error) {
          record = { ...record, coverError: error.message }
          console.warn(`${prefix} 草稿封面设置失败 #${characterId}：${error.message}`)
        }
      }
      record = { ...record, status: 'done', published: false, visibility: record?.visibility || 'private', finishedAt: nowIso() }
      state.items[candidate.key] = record
      saveState(state)
      console.log(`${prefix} 已保留为草稿 #${characterId}：${characterName}`)
      return
    }

    try {
      const patch = { visibility }
      if (grade) patch.grade = grade
      if (record?.coverUrl) {
        patch.avatar_url = record.coverUrl
        patch.cover_url = record.coverUrl
      }
      await api(`/characters/${characterId}`, {
        method: 'PATCH',
        token,
        body: JSON.stringify(patch),
        label: `设置角色 #${characterId}`,
      })
      const published = await api(`/characters/${characterId}/publish`, {
        method: 'POST',
        token,
        body: '{}',
        label: `发布角色 #${characterId}`,
      })
      record = {
        ...record,
        status: 'done',
        published: true,
        visibility,
        grade: grade || published?.data?.grade || record?.grade || null,
        publishedAt: published?.data?.published_at || nowIso(),
        finishedAt: nowIso(),
        lastError: null,
      }
      state.items[candidate.key] = record
      saveState(state)
      stats.published++
      console.log(`${prefix} 已发布 #${characterId}：${characterName}（${visibility}）`)
    } catch (error) {
      record = { ...record, status: 'imported', lastError: error.message, updatedAt: nowIso() }
      state.items[candidate.key] = record
      saveState(state)
      stats.failed++
      failures.push({ base: candidate.key, name: candidate.localName, characterId, error: error.message })
      console.error(`${prefix} 已导入但发布失败 #${characterId}：${characterName}：${error.message}`)
    }
  }

  await runPool(candidates, concurrency, worker)

  state.lastRun = { at: nowIso(), stats: { ...stats }, failures: failures.length }
  saveState(state)

  console.log('\n========== 批量上传结果 ==========')
  console.log(`新导入 ${stats.imported} 张，发布成功 ${stats.published} 张，跳过已完成 ${stats.skipped} 张，失败 ${stats.failed} 张`)
  console.log(`状态文件：${stateFile}`)
  if (failures.length) {
    console.log('\n失败列表（可修正后再次运行同一命令重试）：')
    for (const item of failures.slice(0, 50)) {
      console.log(`  - ${item.name}${item.characterId ? ` #${item.characterId}` : ''}：${item.error}`)
    }
    if (failures.length > 50) console.log(`  ... 另有 ${failures.length - 50} 张，详见状态文件`)
    process.exitCode = 1
  }
}

main().catch((error) => {
  console.error(`\n任务中止：${error.message}`)
  if (error instanceof ApiError && error.details) console.error(JSON.stringify(error.details))
  process.exitCode = 1
})
