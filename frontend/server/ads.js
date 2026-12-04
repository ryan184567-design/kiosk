// 廣告素材同步：從後端下載廣告清單與素材到本機（data/ads/），斷網時訪客螢幕仍可播放
// 規則依後端 docs/ADVERTISEMENT_SYNC.MD：
//   - 開機同步一次，之後每 ADS_SYNC_MINUTES 分鐘（預設 5）同步一次；後端連線恢復時也立即同步
//   - 帶上本機記錄的 version，changed=false 就只檢查本機檔案是否完整
//   - changed=true：本機沒有或 sha256 不同的素材才下載；先存 .part，大小與 sha256 都正確才改成正式檔名
//   - 全部素材都成功才記下新的 version、切換播放清單，再刪除不再使用的檔案；任何一個失敗就保留舊清單，下次再試
//   - 下載前檢查磁碟空間；支援 Range 續傳；單檔連續失敗 3 次放棄這一輪
//   - 同步失敗（斷網等）時保留現有清單與素材，不清空；changed=true 且 items 為空才清空（管理者撤下全部廣告）
//   - 依回應的 server_time 計算時間差，超過 1 分鐘時提供給畫面校正播放時段的判斷
//
// 檔案：
//   data/ads/playlist.json        目前播放清單（version、clockOffsetMs、items）
//   data/ads/files/<id>-<sha前12碼>.<副檔名>   素材（檔名含 sha256，替換素材時不會覆蓋播放中的檔案）
//
// App 需要授權 scope：advertisement.sync、advertisement.file
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { Readable, Transform } from 'node:stream'
import { pipeline } from 'node:stream/promises'
import { callFactory, factoryFetch } from './factoryApi.js'
import { logger } from './logger.js'
import { ADS_DIR } from './paths.js'

export const ADS_FILES_DIR = path.join(ADS_DIR, 'files')
const PLAYLIST_FILE = path.join(ADS_DIR, 'playlist.json')

/** 下載讀取逾時：多久沒收到資料就中斷（影片較大，用「閒置逾時」而非總時間） */
const READ_IDLE_TIMEOUT_MS = 60_000
/** 單檔最多嘗試次數與每次失敗後的等待時間 */
const MAX_ATTEMPTS = 3
const RETRY_DELAYS_MS = [10_000, 30_000]
/** 下載前 token 至少要剩多久效期（避免大檔下載到一半過期） */
const MIN_TOKEN_TTL_MS = 5 * 60_000
/** 磁碟保留空間 */
const DISK_RESERVE_BYTES = 200 * 1024 * 1024
/** 本機與後端時間相差超過此值才校正 */
const CLOCK_SKEW_LIMIT_MS = 60_000

const EXT_BY_MIME = {
  'image/jpeg': 'jpg',
  'image/png': 'png',
  'image/gif': 'gif',
  'image/webp': 'webp',
  'video/mp4': 'mp4',
  'video/webm': 'webm',
  'video/quicktime': 'mov',
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

const syncMinutes = () => {
  const n = Number(process.env.ADS_SYNC_MINUTES)
  return Number.isFinite(n) && n >= 1 ? n : 5
}
const adsEnabled = () => String(process.env.ADS_ENABLED ?? 'true').trim().toLowerCase() !== 'false'

const fileNameOf = (item) => {
  const ext = EXT_BY_MIME[String(item.mime_type || '').toLowerCase()] || (item.media_type === 'video' ? 'mp4' : 'bin')
  const sha = String(item.sha256 || '').toLowerCase().replace(/[^0-9a-f]/g, '').slice(0, 12) || 'nosha'
  return `${Number(item.id)}-${sha}.${ext}`
}

function readPlaylist() {
  try {
    const data = JSON.parse(fs.readFileSync(PLAYLIST_FILE, 'utf8'))
    return { version: data.version ?? null, clockOffsetMs: data.clockOffsetMs || 0, syncedAt: data.syncedAt ?? null, items: Array.isArray(data.items) ? data.items : [] }
  } catch (err) {
    if (err.code !== 'ENOENT') logger.error('Ads', `讀取廣告播放清單失敗：${err.message}`)
    return { version: null, clockOffsetMs: 0, syncedAt: null, items: [] }
  }
}

function writePlaylist(data) {
  fs.mkdirSync(ADS_DIR, { recursive: true })
  const tmp = `${PLAYLIST_FILE}.tmp`
  fs.writeFileSync(tmp, JSON.stringify(data, null, 2), 'utf8')
  fs.renameSync(tmp, PLAYLIST_FILE)
}

/** 'YYYY-MM-DD HH:mm:ss'（後端時區，與訪客機相同）→ 毫秒；格式不符回傳 NaN */
const parseServerTime = (s) => (typeof s === 'string' ? new Date(s.trim().replace(' ', 'T')).getTime() : NaN)

/** 本機檔案是否存在且大小正確 */
function fileOk(item) {
  try {
    return fs.statSync(path.join(ADS_FILES_DIR, fileNameOf(item))).size === Number(item.file_size)
  } catch {
    return false
  }
}

async function sha256Of(file) {
  const hash = crypto.createHash('sha256')
  await pipeline(fs.createReadStream(file), hash)
  return hash.digest('hex')
}

/** 下載一個素材到 files/，成功才回傳；失敗丟出錯誤（err.permanent = 不需重試，例如 404） */
async function downloadOnce(item) {
  const finalPath = path.join(ADS_FILES_DIR, fileNameOf(item))
  const partPath = `${finalPath}.part`
  const expected = Number(item.file_size)
  let have = 0
  try {
    have = fs.statSync(partPath).size
  } catch {
    have = 0
  }
  // 暫存檔比預期還大：不可能正確，重頭下載
  if (have >= expected && expected > 0) {
    fs.rmSync(partPath, { force: true })
    have = 0
  }

  const controller = new AbortController()
  let idleTimer = setTimeout(() => controller.abort(), READ_IDLE_TIMEOUT_MS)
  const resetIdle = () => {
    clearTimeout(idleTimer)
    idleTimer = setTimeout(() => controller.abort(), READ_IDLE_TIMEOUT_MS)
  }

  try {
    const res = await factoryFetch(`/advertisement/files/${Number(item.id)}`, {
      headers: have > 0 ? { Range: `bytes=${have}-` } : {},
      signal: controller.signal,
      minTokenTtlMs: MIN_TOKEN_TTL_MS,
    })
    if (res.status === 404) {
      await res.body?.cancel().catch(() => {})
      const err = new Error('素材已停用、過期或刪除（404）')
      err.permanent = true
      throw err
    }
    if (res.status === 416) {
      // Range 超出範圍：暫存檔有問題，刪掉重來
      await res.body?.cancel().catch(() => {})
      fs.rmSync(partPath, { force: true })
      throw new Error('續傳範圍錯誤（416），將重新下載')
    }
    if (res.status !== 200 && res.status !== 206) {
      await res.body?.cancel().catch(() => {})
      const err = new Error(`下載失敗（HTTP ${res.status}）`)
      err.permanent = res.status === 403
      throw err
    }
    // 伺服器不支援續傳（回 200）時從頭寫入
    const append = res.status === 206 && have > 0
    const counter = new Transform({
      transform(chunk, _enc, cb) {
        resetIdle()
        cb(null, chunk)
      },
    })
    fs.mkdirSync(ADS_FILES_DIR, { recursive: true })
    await pipeline(Readable.fromWeb(res.body), counter, fs.createWriteStream(partPath, { flags: append ? 'a' : 'w' }))
  } finally {
    clearTimeout(idleTimer)
  }

  const size = fs.statSync(partPath).size
  if (size !== expected) {
    // 比預期小：保留暫存檔供下次續傳；比預期大：刪掉重來
    if (size > expected) fs.rmSync(partPath, { force: true })
    throw new Error(`檔案大小不符（收到 ${size}，應為 ${expected} bytes）`)
  }
  const sha = await sha256Of(partPath)
  if (sha.toLowerCase() !== String(item.sha256).toLowerCase()) {
    fs.rmSync(partPath, { force: true })
    throw new Error('sha256 驗證失敗，已刪除暫存檔')
  }
  fs.renameSync(partPath, finalPath)
}

async function download(item) {
  for (let attempt = 1; ; attempt++) {
    try {
      await downloadOnce(item)
      logger.info('Ads', `已下載廣告素材 #${item.id}「${item.title}」（${(Number(item.file_size) / 1024 / 1024).toFixed(1)} MB）`)
      return
    } catch (err) {
      const last = attempt >= MAX_ATTEMPTS || err.permanent
      logger.warning('Ads', `下載廣告素材 #${item.id}「${item.title}」失敗（第 ${attempt} 次）：${err.message}`)
      if (last) throw err
      await sleep(RETRY_DELAYS_MS[attempt - 1] ?? RETRY_DELAYS_MS.at(-1))
    }
  }
}

async function freeBytes() {
  try {
    fs.mkdirSync(ADS_DIR, { recursive: true })
    const s = await fs.promises.statfs(ADS_DIR)
    return Number(s.bavail) * Number(s.bsize)
  } catch {
    return Infinity // 無法取得時不阻擋
  }
}

/** 刪除播放清單沒用到的素材與殘留暫存檔（下載中的 .part 只在全部成功後清理） */
function cleanup(items) {
  const keep = new Set(items.map(fileNameOf))
  let names = []
  try {
    names = fs.readdirSync(ADS_FILES_DIR)
  } catch {
    return
  }
  for (const name of names) {
    if (keep.has(name)) continue
    try {
      fs.rmSync(path.join(ADS_FILES_DIR, name), { force: true })
      logger.info('Ads', `已刪除不再使用的廣告素材：${name}`)
    } catch (err) {
      // Windows 上播放中的檔案可能無法刪除，下次同步再清
      logger.warning('Ads', `暫時無法刪除廣告素材 ${name}：${err.code || err.message}`)
    }
  }
}

/** 確保清單內的素材都已下載且大小正確；全部成功才回傳 true */
async function ensureFiles(items) {
  const missing = items.filter((i) => !fileOk(i))
  if (!missing.length) return true

  const needBytes = missing.reduce((n, i) => n + Number(i.file_size || 0), 0)
  const free = await freeBytes()
  if (free < needBytes + DISK_RESERVE_BYTES) {
    logger.error('Ads', `磁碟空間不足，暫不下載廣告素材（需要 ${(needBytes / 1024 / 1024).toFixed(1)} MB，剩餘 ${(free / 1024 / 1024).toFixed(1)} MB）`)
    return false
  }

  let allOk = true
  for (const item of missing) {
    try {
      await download(item)
    } catch {
      allOk = false
    }
  }
  return allOk
}

/**
 * @param {{ onUpdated?: (playlist) => void }} opts  onUpdated：播放清單切換後通知（socket 廣播 ads:updated）
 */
export function createAdsSync({ onUpdated } = {}) {
  let playlist = readPlaylist()
  let running = null
  let timer = null
  let lastError = ''
  let scopeWarned = false

  async function syncNow() {
    let r
    try {
      r = await callFactory('GET', '/advertisement/sync', { query: { version: playlist.version || undefined } })
    } catch (err) {
      // 斷網、未設定後端：維持現有清單繼續播放
      if (err.message !== lastError) logger.warning('Ads', `廣告同步略過：${err.message}`)
      lastError = err.message
      return
    }

    if (r.status !== 200 || r.data?.status === false) {
      const msg = r.data?.error_message || `HTTP ${r.status}`
      if (r.status === 403) {
        if (!scopeWarned) logger.error('Ads', `廣告同步被拒絕：${msg}（App 需授權 advertisement.sync、advertisement.file）`)
        scopeWarned = true
      } else if (msg !== lastError) {
        logger.error('Ads', `廣告同步失敗：${msg}`)
      }
      lastError = msg
      return
    }
    scopeWarned = false

    const d = r.data.data || {}
    // 校時：本機與後端相差超過 1 分鐘時，播放時段改用校正後的時間判斷
    const serverMs = parseServerTime(d.server_time)
    let clockOffsetMs = 0
    if (Number.isFinite(serverMs)) {
      const diff = serverMs - Date.now()
      if (Math.abs(diff) > CLOCK_SKEW_LIMIT_MS) {
        clockOffsetMs = diff
        logger.warning('Ads', `本機時間與後端相差 ${Math.round(diff / 1000)} 秒，播放時段將以校正後的時間判斷，請通知維運人員校時`)
      }
    }

    if (!d.changed) {
      // 清單沒變：檢查本機素材是否被刪除或損壞
      if (clockOffsetMs !== playlist.clockOffsetMs) {
        playlist = { ...playlist, clockOffsetMs }
        writePlaylist(playlist)
        onUpdated?.(playlist)
      }
      if (!(await ensureFiles(playlist.items))) lastError = '部分素材無法下載'
      else lastError = ''
      return
    }

    const items = (Array.isArray(d.items) ? d.items : []).filter((i) => i && i.id && i.sha256 && i.file_size)
    const ok = await ensureFiles(items)
    if (!ok) {
      lastError = '部分素材下載失敗，保留舊播放清單'
      logger.warning('Ads', `${lastError}，下次同步再試`)
      return
    }

    playlist = { version: d.version, clockOffsetMs, syncedAt: new Date().toISOString(), items }
    writePlaylist(playlist)
    cleanup(items)
    lastError = ''
    logger.info('Ads', `廣告播放清單已更新：共 ${items.length} 則（version ${d.version}）`)
    onUpdated?.(playlist)
  }

  /** 同步一次（同一時間只有一輪） */
  function sync() {
    if (!adsEnabled()) return Promise.resolve()
    if (!running) {
      running = syncNow()
        .catch((err) => logger.error('Ads', `廣告同步發生錯誤：${err.message}`))
        .finally(() => {
          running = null
        })
    }
    return running
  }

  function schedule() {
    clearTimeout(timer)
    timer = setTimeout(async () => {
      await sync()
      schedule()
    }, syncMinutes() * 60_000)
  }

  return {
    sync,
    start() {
      // 稍等其他服務啟動完成再進行第一次同步
      setTimeout(() => sync().finally(schedule), 5_000)
      logger.info('Ads', `廣告同步已啟動（每 ${syncMinutes()} 分鐘）`)
      return this
    },
    stop() {
      clearTimeout(timer)
    },
    /** 畫面用的播放清單：素材改為本機網址 /ads-media/<檔名>，只列出檔案已在本機的項目 */
    getPlaylist() {
      return {
        enabled: adsEnabled(),
        version: playlist.version,
        clockOffsetMs: playlist.clockOffsetMs || 0,
        syncedAt: playlist.syncedAt,
        lastError,
        items: playlist.items
          .filter(fileOk)
          .sort((a, b) => Number(a.order) - Number(b.order))
          .map((i) => ({
            id: i.id,
            title: i.title,
            order: i.order,
            mediaType: i.media_type,
            mimeType: i.mime_type,
            duration: i.duration ?? null,
            schedule: i.schedule || null,
            src: `/ads-media/${fileNameOf(i)}`,
          })),
      }
    },
  }
}
