#!/usr/bin/env node
/**
 * 线上角色卡批量 AI 处理脚本：平台分类 + 游玩攻略生成（并发 / 可复用 / 断点续跑）。
 *
 * 分类规则与词表在 config/character_taxonomy.php；攻略规则在 config/character_play_guide.php；
 * 两次模型调用都在后端完成，复用线上已启用的 chat 模型连接，本地脚本不保存模型 API Key。
 *
 * 默认扫描线上已上线角色卡，补齐缺失的「平台分类」和「游玩攻略」（play_guide）：
 *   node scripts/classify-character-taxonomy.mjs --dry-run
 *   node scripts/classify-character-taxonomy.mjs --tasks guide --limit 2 --concurrency 1
 *   node scripts/classify-character-taxonomy.mjs --concurrency 3
 *
 * 已分类 / 已有攻略的卡片默认跳过；失败卡片重跑自动重试；--force 可强制重新生成。
 */

import fs from 'node:fs'
import path from 'node:path'
import os from 'node:os'
import crypto from 'node:crypto'
import { parseArgs } from 'node:util'

const DEFAULT_BASE_URL =
  process.env.CHARACTER_CLASSIFY_BASE_URL ||
  'https://able-lightslategray-grasshopper-79.hostingersite.com/api/v1'

const HELP = `角色卡批量 AI 处理脚本：平台分类 + 游玩攻略（并发 / 可复用 / 断点续跑）

用法：
  node scripts/classify-character-taxonomy.mjs [选项]

认证（二选一）：
  --email <管理员邮箱> --password <密码>
    或环境变量 CHARACTER_CLASSIFY_EMAIL / CHARACTER_CLASSIFY_PASSWORD
  --token <Sanctum token>
    或环境变量 CHARACTER_CLASSIFY_TOKEN / CHARACTER_IMPORT_TOKEN

选项：
  --base-url <URL>       后端 API 根地址（默认线上 /api/v1）
  --tasks <任务>         all（默认：分类 + 攻略）/ taxonomy（仅分类）/ guide（仅生成攻略）
  --dry-run              只扫描线上卡片与待处理数量，不调用 AI、不写库
  --limit <N>            本次每个任务最多处理 N 张卡片
  --only <关键词/ID>     只处理名称包含关键词或指定 ID 的卡片（逗号分隔）
  --concurrency <N>      并发分析数量（默认 3，建议 1–4，避免触发模型速率限制）
  --force                强制重新处理分类与攻略（覆盖已有内容）
  --force-guide          只强制重新生成已有游玩攻略
  --all                  包含非公开 / 草稿卡片（默认只处理已上线：published + public）
  --state <文件>         断点续跑状态文件，默认保存在用户目录 ~/.tutubang-character-taxonomy/
  --retries <N>          单张失败重试次数（默认 3）
  --help                 显示帮助

示例：
  node scripts/classify-character-taxonomy.mjs --dry-run
  node scripts/classify-character-taxonomy.mjs --tasks guide --limit 2 --concurrency 1
  node scripts/classify-character-taxonomy.mjs --tasks guide --concurrency 3
  node scripts/classify-character-taxonomy.mjs --concurrency 3
  node scripts/classify-character-taxonomy.mjs --force-guide --only 766 --tasks guide
`

let cli
try {
  cli = parseArgs({
    allowPositionals: true,
    options: {
      'base-url': { type: 'string' },
      email: { type: 'string' },
      password: { type: 'string' },
      token: { type: 'string' },
      'dry-run': { type: 'boolean', default: false },
      limit: { type: 'string' },
      only: { type: 'string' },
      tasks: { type: 'string', default: 'all' },
      concurrency: { type: 'string', default: '3' },
      force: { type: 'boolean', default: false },
      'force-guide': { type: 'boolean', default: false },
      all: { type: 'boolean', default: false },
      state: { type: 'string' },
      retries: { type: 'string', default: '3' },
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
const dryRun = Boolean(values['dry-run'])
const force = Boolean(values.force)
const forceGuide = Boolean(values.force || values['force-guide'])
const includeAll = Boolean(values.all)
const concurrency = Math.max(1, Math.min(16, Number.parseInt(values.concurrency || '3', 10) || 3))
const retries = Math.max(1, Math.min(8, Number.parseInt(values.retries || '3', 10) || 3))
const limit = values.limit ? Math.max(1, Number.parseInt(values.limit, 10) || 0) : 0
const onlyTerms = String(values.only || '')
  .split(/[,，]/)
  .map((item) => item.trim().toLowerCase())
  .filter(Boolean)
const tasksInput = String(values.tasks || 'all').toLowerCase()
const taskTokens = tasksInput.split(/[,，\s]+/).map((item) => item.trim()).filter(Boolean)
const wantTaxonomy = taskTokens.some((item) => ['all', 'both', 'taxonomy', 'classify', 'class'].includes(item))
const wantGuide = taskTokens.some((item) => ['all', 'both', 'guide', 'guides', 'play-guide', 'play_guide'].includes(item))
if (!wantTaxonomy && !wantGuide) {
  console.error(`未知 --tasks 值：${values.tasks}\n\n${HELP}`)
  process.exit(2)
}
const scopeTag = includeAll ? 'all' : 'online'
const stateHash = crypto
  .createHash('sha1')
  .update(`${baseUrl}|${scopeTag}`)
  .digest('hex')
  .slice(0, 12)
const stateDir = path.join(os.homedir(), '.tutubang-character-taxonomy')
const stateFile = path.resolve(values.state || path.join(stateDir, `${stateHash}.json`))

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))
const nowIso = () => new Date().toISOString()

function loadState() {
  try {
    if (!fs.existsSync(stateFile)) return { version: 2, baseUrl, scope: scopeTag, items: {} }
    const parsed = JSON.parse(fs.readFileSync(stateFile, 'utf8'))
    if (!parsed || typeof parsed !== 'object' || !parsed.items) throw new Error('状态文件格式不正确')
    return parsed
  } catch (error) {
    console.error(`读取状态文件失败（${stateFile}）：${error.message}`)
    console.error('请修复或删除该状态文件后重试。')
    process.exit(2)
  }
}

function saveState(state) {
  fs.mkdirSync(path.dirname(stateFile), { recursive: true })
  state.updatedAt = nowIso()
  const payload = JSON.stringify(state, null, 2)
  const tmp = `${stateFile}.${process.pid}.tmp`
  fs.writeFileSync(tmp, payload)
  // Windows 下杀毒 / 其它进程短暂占用时 rename 可能 EPERM：重试后直接覆盖写入，避免中断整个批次
  for (let attempt = 0; attempt < 6; attempt++) {
    try {
      fs.renameSync(tmp, stateFile)
      return
    } catch (error) {
      if (!['EPERM', 'EBUSY', 'EACCES'].includes(error?.code) || attempt === 5) {
        if (!['EPERM', 'EBUSY', 'EACCES'].includes(error?.code)) throw error
        break
      }
      Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 25 * (attempt + 1))
    }
  }
  fs.writeFileSync(stateFile, payload)
  try {
    fs.unlinkSync(tmp)
  } catch {
    /* 临时文件已被占用时忽略 */
  }
}

class ApiError extends Error {
  constructor(status, message, payload) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.payload = payload
  }
}

async function api(pathname, options = {}) {
  const { method = 'GET', token, body, retries: maxRetries = 3, timeout = 120_000, label = pathname } = options
  const url = `${baseUrl}${pathname}`
  let lastError
  for (let attempt = 1; attempt <= maxRetries; attempt++) {
    try {
      const headers = { Accept: 'application/json' }
      if (token) headers.Authorization = `Bearer ${token}`
      if (body !== undefined) headers['Content-Type'] = 'application/json'
      const response = await fetch(url, {
        method,
        headers,
        body: body === undefined ? undefined : JSON.stringify(body),
        signal: AbortSignal.timeout(timeout),
      })
      const text = await response.text()
      let payload = null
      try {
        payload = text ? JSON.parse(text) : {}
      } catch {
        payload = null
      }
      if (response.ok && payload?.success !== false) return payload || {}
      const message = payload?.message || `HTTP ${response.status}`
      const error = new ApiError(response.status, String(message), payload)
      const retryable = response.status === 408 || response.status === 429 || response.status >= 500
      if (retryable && attempt < maxRetries) {
        const retryAfter = Number(response.headers.get('retry-after'))
        const rateLimited = response.status === 429 || /速率|Token Plan|rate limit|2062/i.test(message)
        const waitMs = Number.isFinite(retryAfter) && retryAfter > 0
          ? Math.min(60_000, retryAfter * 1000)
          : rateLimited
            ? Math.min(65_000, 12_000 * attempt + Math.floor(Math.random() * 1500))
            : Math.min(30_000, 1000 * 2 ** (attempt - 1) + Math.floor(Math.random() * 400))
        console.warn(`  ↻ ${label} HTTP ${response.status}，${waitMs}ms 后重试（${attempt}/${maxRetries}）：${message}`)
        await sleep(waitMs)
        lastError = error
        continue
      }
      throw error
    } catch (error) {
      if (error instanceof ApiError) {
        if (!(error.status === 408 || error.status === 429 || error.status >= 500) || attempt >= maxRetries) throw error
        lastError = error
        continue
      }
      lastError = error
      if (attempt < maxRetries) {
        const waitMs = Math.min(30_000, 1000 * 2 ** (attempt - 1) + Math.floor(Math.random() * 400))
        const reason = error?.name === 'TimeoutError' ? `请求超时（${Math.round(timeout / 1000)}s）` : error?.message || String(error)
        console.warn(`  ↻ ${label} 网络错误，${waitMs}ms 后重试（${attempt}/${maxRetries}）：${reason}`)
        await sleep(waitMs)
        continue
      }
      const reason = error?.name === 'TimeoutError' ? `请求超时（${Math.round(timeout / 1000)}s）` : error?.message || String(error)
      throw new Error(`${label} 失败：${reason}`)
    }
  }
  throw lastError || new Error(`${label} 失败`)
}

async function login() {
  const directToken = values.token || process.env.CHARACTER_CLASSIFY_TOKEN || process.env.CHARACTER_IMPORT_TOKEN
  if (directToken) return String(directToken).trim()
  const email = String(
    values.email || process.env.CHARACTER_CLASSIFY_EMAIL || process.env.CHARACTER_IMPORT_EMAIL || '',
  ).trim()
  const password = String(
    values.password || process.env.CHARACTER_CLASSIFY_PASSWORD || process.env.CHARACTER_IMPORT_PASSWORD || '',
  )
  if (!email || !password) {
    throw new Error(
      '缺少登录凭据：请传 --email/--password，或设置 CHARACTER_CLASSIFY_EMAIL / CHARACTER_CLASSIFY_PASSWORD',
    )
  }
  const result = await api('/auth/login', {
    method: 'POST',
    body: { email, password },
    retries,
    timeout: 30_000,
    label: '管理员登录',
  })
  const token = result?.data?.token
  if (!token) throw new Error('登录响应中没有 token')
  const user = result?.data?.user
  console.log(`已登录：${user?.name || user?.email || email}${user?.role ? `（${user.role}）` : ''}`)
  return token
}

async function fetchAllCharacters(token) {
  const all = []
  let page = 1
  let lastPage = 1
  do {
    const query = new URLSearchParams({
      page: String(page),
      per_page: '100',
      ...(includeAll ? {} : { status: 'published', visibility: 'public' }),
    })
    const result = await api(`/characters?${query.toString()}`, {
      token,
      retries,
      timeout: 120_000,
      label: `读取角色卡第 ${page} 页`,
    })
    const rows = Array.isArray(result?.data) ? result.data : []
    all.push(...rows)
    lastPage = Math.max(1, Number(result?.meta?.last_page ?? 1))
    if (!rows.length) break
    page += 1
  } while (page <= lastPage && page <= 500)
  return all
}

function matchesOnly(card) {
  if (!onlyTerms.length) return true
  const id = String(card.id)
  const name = String(card.name || '').toLowerCase()
  return onlyTerms.some((term) => id === term || name.includes(term))
}

function isClassified(card) {
  return (
    card?.taxonomy_status === 'classified' &&
    Array.isArray(card.taxonomy_terms) &&
    card.taxonomy_terms.length > 0
  )
}

function hasGuide(card) {
  return typeof card?.play_guide === 'string' && card.play_guide.trim() !== ''
}

function termSlugsOf(card) {
  return (Array.isArray(card.taxonomy_terms) ? card.taxonomy_terms : []).map((term) => term.slug).filter(Boolean)
}

async function runPool(items, limitCount, worker) {
  let next = 0
  let active = 0
  await new Promise((resolve, reject) => {
    const start = () => {
      while (active < limitCount && next < items.length) {
        const index = next++
        active += 1
        Promise.resolve()
          .then(() => worker(items[index], index))
          .catch(reject)
          .finally(() => {
            active -= 1
            if (next >= items.length && active === 0) resolve()
            else start()
          })
      }
      if (items.length === 0) resolve()
    }
    start()
  })
}

function countBy(items, keyFn) {
  return items.reduce((acc, item) => {
    const key = keyFn(item)
    acc[key] = (acc[key] || 0) + 1
    return acc
  }, {})
}

function formatCounts(counts, fallback = '—') {
  const entries = Object.entries(counts)
  return entries.length ? entries.map(([key, count]) => `${key}=${count}`).join('，') : fallback
}

function taskStateItem(state, card) {
  const id = String(card.id)
  if (!state.items[id] || typeof state.items[id] !== 'object') state.items[id] = {}
  state.items[id].name = card.name || state.items[id].name || ''
  return state.items[id]
}

async function runTaskQueue({ kind, target, token, state, stats, failures, startedAt }) {
  const isGuide = kind === 'guide'
  const labelText = isGuide ? '攻略' : '分类'
  let processed = 0

  const worker = async (card) => {
    const seq = ++processed
    const label = `#${card.id} ${card.name || ''}`.trim()
    const item = taskStateItem(state, card)
    const previous = item[kind] || {}
    try {
      const result = isGuide
        ? await api(`/admin/characters/${card.id}/generate-play-guide`, {
            method: 'POST',
            token,
            body: { force: forceGuide },
            retries,
            timeout: 240_000,
            label: `攻略 ${label}`,
          })
        : await api(`/admin/characters/${card.id}/classify-taxonomy`, {
            method: 'POST',
            token,
            body: { force },
            retries,
            timeout: 120_000,
            label: `分类 ${label}`,
          })
      const data = result?.data || {}
      const character = data.character || {}
      const reused = Boolean(data.reused)
      if (isGuide) {
        const chars = Number(data.play_guide_chars ?? (character.play_guide ? character.play_guide.length : 0))
        item.guide = {
          status: 'done',
          play_guide_status: character.play_guide_status || 'ready',
          model: data.model || previous.model || null,
          version: character.play_guide_version || null,
          play_guide_chars: chars,
          reused,
          attempts: (previous.attempts || 0) + 1,
          updatedAt: nowIso(),
          lastError: null,
        }
        saveState(state)
        if (reused) stats.reused += 1
        else stats.ok += 1
        const elapsed = ((Date.now() - startedAt) / 1000).toFixed(0)
        console.log(
          `[攻略 ${seq}/${target.length}] ✓ #${card.id} ${character.name || card.name} → ${chars} 字${reused ? '（已有攻略，复用）' : ''}（${elapsed}s）`,
        )
      } else {
        const slugs = Array.isArray(data.term_slugs) ? data.term_slugs : termSlugsOf(character)
        const terms = Array.isArray(character.taxonomy_terms)
          ? character.taxonomy_terms.map((term) => ({
              category: term.category,
              slug: term.slug,
              name: term.name,
            }))
          : []
        item.card_level = character.card_level || card.card_level || null
        item.taxonomy = {
          status: 'done',
          taxonomy_status: character.taxonomy_status || 'classified',
          term_slugs: slugs,
          terms,
          confidence: data.confidence ?? null,
          model: data.model || previous.model || null,
          reused,
          attempts: (previous.attempts || 0) + 1,
          updatedAt: nowIso(),
          lastError: null,
        }
        saveState(state)
        if (reused) stats.reused += 1
        else stats.ok += 1
        const elapsed = ((Date.now() - startedAt) / 1000).toFixed(0)
        console.log(
          `[分类 ${seq}/${target.length}] ✓ #${card.id} ${character.name || card.name} → ${character.card_level || card.card_level || '—'}｜${slugs.join(', ')}（${elapsed}s）`,
        )
      }
    } catch (error) {
      const message = error?.message || String(error)
      item[kind] = {
        ...previous,
        status: 'failed',
        attempts: (previous.attempts || 0) + 1,
        lastError: message,
        updatedAt: nowIso(),
      }
      saveState(state)
      stats.failed += 1
      failures.push({ task: labelText, id: card.id, name: card.name || '', error: message })
      console.error(`[${labelText} ${seq}/${target.length}] ✗ #${card.id} ${card.name || ''}：${message}`)
    }
  }

  console.log(`\n开始并发${labelText === '攻略' ? '生成游玩攻略' : '平台分类'}：${target.length} 张，并发 ${concurrency}，单张最多重试 ${retries} 次\n`)
  await runPool(target, concurrency, worker)
}

async function main() {
  console.log(`后端 API：${baseUrl}`)
  console.log(`处理范围：${includeAll ? '全部角色卡' : '已上线角色卡（published + public）'}`)
  console.log(`任务：${[wantTaxonomy ? '平台分类' : null, wantGuide ? '游玩攻略' : null].filter(Boolean).join(' + ')}`)
  console.log(`状态文件：${stateFile}`)
  const token = await login()
  const characters = await fetchAllCharacters(token)
  console.log(`读取角色卡 ${characters.length} 张`)

  const matched = characters.filter(matchesOnly)
  const taxonomyPending = matched.filter((card) => force || !isClassified(card))
  const guidePending = matched.filter((card) => forceGuide || !hasGuide(card) || card.play_guide_status === 'failed')
  const taxonomyTarget = wantTaxonomy ? (limit ? taxonomyPending.slice(0, limit) : taxonomyPending) : []
  const guideTarget = wantGuide ? (limit ? guidePending.slice(0, limit) : guidePending) : []

  console.log(
    `范围匹配 ${matched.length} 张：分类待处理 ${taxonomyPending.length} 张，攻略待生成 ${guidePending.length} 张` +
      `${force ? '（--force 强制重跑）' : forceGuide ? '（--force-guide 强制重写攻略）' : ''}`,
  )
  console.log(`卡结构分级：${formatCounts(countBy(characters, (card) => card.card_level || '未分级'))}`)
  console.log(`分类状态：${formatCounts(countBy(characters, (card) => card.taxonomy_status || 'pending'))}`)
  console.log(
    `攻略状态：${formatCounts(countBy(characters, (card) => card.play_guide_status || (hasGuide(card) ? 'pending' : 'missing')))}`,
  )

  if (dryRun) {
    if (wantTaxonomy) {
      console.log(`\n分类本次待处理 ${taxonomyTarget.length} 张，前 8 张示例：`)
      for (const card of taxonomyTarget.slice(0, 8)) {
        console.log(`  - #${card.id} ${card.name}（${card.card_level || '未分级'}，${card.taxonomy_status || 'pending'}）`)
      }
    }
    if (wantGuide) {
      console.log(`\n攻略本次待生成 ${guideTarget.length} 张，前 8 张示例：`)
      for (const card of guideTarget.slice(0, 8)) {
        console.log(`  - #${card.id} ${card.name}（${card.card_level || '未分级'}，${card.play_guide_status || 'pending'}）`)
      }
    }
    console.log('\n这是 --dry-run，未调用 AI、未写库。')
    return
  }

  if (!taxonomyTarget.length && !guideTarget.length) {
    console.log('\n没有待处理的角色卡。')
    return
  }

  const state = loadState()
  state.version = 2
  const stats = {
    taxonomy: { ok: 0, reused: 0, failed: 0 },
    guide: { ok: 0, reused: 0, failed: 0 },
  }
  const failures = []
  const startedAt = Date.now()

  if (taxonomyTarget.length) {
    await runTaskQueue({
      kind: 'taxonomy',
      target: taxonomyTarget,
      token,
      state,
      stats: stats.taxonomy,
      failures,
      startedAt,
    })
  }
  if (guideTarget.length) {
    await runTaskQueue({
      kind: 'guide',
      target: guideTarget,
      token,
      state,
      stats: stats.guide,
      failures,
      startedAt,
    })
  }

  state.lastRun = {
    at: nowIso(),
    scope: scopeTag,
    tasks: [wantTaxonomy ? 'taxonomy' : null, wantGuide ? 'guide' : null].filter(Boolean),
    force,
    forceGuide,
    counts: {
      taxonomy: taxonomyTarget.length,
      guide: guideTarget.length,
    },
    stats: { taxonomy: { ...stats.taxonomy }, guide: { ...stats.guide } },
    failures: failures.length,
  }
  saveState(state)

  const minutes = ((Date.now() - startedAt) / 60_000).toFixed(1)
  console.log('\n========== 角色卡批量处理结果 ==========')
  if (taxonomyTarget.length) {
    console.log(
      `平台分类：成功 ${stats.taxonomy.ok} 张，复用已有 ${stats.taxonomy.reused} 张，失败 ${stats.taxonomy.failed} 张`,
    )
  } else if (wantTaxonomy) {
    console.log('平台分类：无待处理卡片')
  }
  if (guideTarget.length) {
    console.log(
      `游玩攻略：生成 ${stats.guide.ok} 张，复用已有 ${stats.guide.reused} 张，失败 ${stats.guide.failed} 张`,
    )
  } else if (wantGuide) {
    console.log('游玩攻略：无待生成卡片')
  }
  console.log(`耗时 ${minutes} 分钟；状态文件：${stateFile}`)
  if (failures.length) {
    console.log('\n失败列表（修正后重新运行同一命令会只重试未处理 / 失败卡片）：')
    for (const item of failures.slice(0, 50)) {
      console.log(`  - [${item.task}] #${item.id} ${item.name}：${item.error}`)
    }
    if (failures.length > 50) console.log(`  ... 另有 ${failures.length - 50} 张`)
    process.exitCode = 1
  }
}

main().catch((error) => {
  console.error(`\n任务中止：${error?.message || error}`)
  if (error instanceof ApiError && error.payload?.errors) {
    console.error(JSON.stringify(error.payload.errors))
  }
  process.exitCode = 1
})
