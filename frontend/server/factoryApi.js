// 後端訪客機 API（Partner API：/api/factory/*）的 token 管理與代理
//
// 後端以 App（機器）身份認證：用 app_id + HMAC-SHA256 簽名換取 access token。
// app_secret 不可經網路傳送，也不能放在瀏覽器，因此由本機服務保管密鑰、換 token，
// 前端只呼叫本機的 /api/factory/*，由這裡帶上 Bearer token 轉送到後端。
//
// 設定（.env，每次請求時讀取，系統設定修改後立即生效）：
//   FACTORY_API_BASE    後端網址，例 http://kiosk.test:8080
//   FACTORY_APP_ID      後台建立 App 時取得的 app_id
//   FACTORY_APP_SECRET  App 的密鑰（只用於本機簽名）
//   FACTORY_KIOSK_ID    這台訪客機的編號（例 KIOSK-01）；所有訪客機共用同一組 App，
//                       後端靠每次請求帶的 kiosk_id 分辨是哪一台（GET 加在 query string、POST 加在請求內容）
//   FACTORY_TIMEOUT     單次請求逾時秒數（預設 10）
import crypto from 'node:crypto'
import { Router } from 'express'
import { applyIdCardFields, stripIdCard } from './idcardFields.js'
import { logger } from './logger.js'
import { isOnline, reportFailure, reportSuccess } from './network.js'

const TOKEN_PATH = '/api/factory/token'
// token 提前多久視為過期（秒），避免送出途中剛好過期
const TOKEN_EARLY_EXPIRE = 10

// 允許前端呼叫的後端 API（token 端點不對外）
const ALLOWED = new Set([
  'GET /data_setting/index',
  'GET /guest/applies',
  'GET /guest/slot',
  'POST /guest/create',
  'POST /guest/done',
  'POST /guest/leave',
])

function getConfig() {
  const timeout = Number(process.env.FACTORY_TIMEOUT)
  return {
    base: String(process.env.FACTORY_API_BASE || '').trim().replace(/\/+$/, ''),
    appId: String(process.env.FACTORY_APP_ID || '').trim(),
    secret: String(process.env.FACTORY_APP_SECRET || '').trim(),
    kioskId: String(process.env.FACTORY_KIOSK_ID || '').trim(),
    timeoutMs: (Number.isFinite(timeout) && timeout > 0 ? timeout : 10) * 1000,
  }
}

/** 本機服務自己產生的錯誤（非後端回應），附上要回給前端的狀態碼與錯誤代碼 */
class FactoryError extends Error {
  constructor(message, { status = 500, errorCode = -1, cause } = {}) {
    super(message, { cause })
    this.status = status
    this.errorCode = errorCode
  }
}

// ── token ─────────────────────────────────────────────

let cached = null // { token, expiresAt（毫秒）, configKey }
let pending = null // 換取中的 Promise（同時多個請求共用）
let clockOffset = 0 // 伺服器時間 - 本機時間（秒），時間窗失敗時校準

const configKey = (c) => `${c.base}|${c.appId}|${c.secret}`

async function fetchJson(url, { method = 'GET', headers = {}, body, timeoutMs }) {
  let res
  try {
    res = await fetch(url, {
      method,
      headers: { Accept: 'application/json', ...headers, ...(body !== undefined && { 'Content-Type': 'application/json' }) },
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: AbortSignal.timeout(timeoutMs),
    })
  } catch (err) {
    const timedOut = err?.name === 'TimeoutError'
    reportFailure(timedOut ? '連線逾時' : err?.cause?.code || err.message)
    throw new FactoryError(timedOut ? '連線後端逾時' : `無法連線到後端：${err?.cause?.code || err.message}`, {
      status: timedOut ? 504 : 502,
      cause: err,
    })
  }
  reportSuccess()
  const text = await res.text()
  let data = null
  try {
    data = text ? JSON.parse(text) : {}
  } catch {
    throw new FactoryError(`後端回應不是 JSON（HTTP ${res.status}）`, { status: 502 })
  }
  return { status: res.status, ok: res.ok, data }
}

async function requestToken(config, retried = false) {
  const timestamp = Math.floor(Date.now() / 1000) + clockOffset
  const nonce = crypto.randomBytes(16).toString('hex')
  const sign = crypto.createHmac('sha256', config.secret).update(`${config.appId}|${timestamp}|${nonce}`).digest('hex')

  const res = await fetchJson(`${config.base}${TOKEN_PATH}`, {
    method: 'POST',
    body: { app_id: config.appId, timestamp, nonce, sign },
    timeoutMs: config.timeoutMs,
  })

  if (res.ok && res.data?.status !== false && res.data?.data?.access_token) {
    const { access_token: token, expires_in: expiresIn } = res.data.data
    const ttl = Math.max(Number(expiresIn) - TOKEN_EARLY_EXPIRE, 1)
    logger.info('Factory', `已取得後端 access token（有效 ${expiresIn} 秒）`)
    return { token, expiresAt: Date.now() + ttl * 1000, configKey: configKey(config) }
  }

  // 時間窗失敗：後端回傳 server_time，校準時鐘後重試一次
  const serverTime = Number(res.data?.server_time ?? res.data?.data?.server_time)
  if (res.status === 401 && Number.isFinite(serverTime) && serverTime > 0 && !retried) {
    clockOffset = serverTime - Math.floor(Date.now() / 1000)
    logger.warning('Factory', `本機與後端時間相差 ${clockOffset} 秒，校準後重新換取 token`)
    return requestToken(config, true)
  }

  const message = res.data?.error_message || `HTTP ${res.status}`
  logger.error('Factory', `換取後端 access token 失敗：${message}`, { status: res.status, appId: config.appId })
  throw new FactoryError(`後端認證失敗：${message}`, { status: res.status === 429 ? 429 : 401, errorCode: res.data?.error_code ?? -3 })
}

/**
 * 取得有效的 token（快取到快過期為止）
 * @param {{ force?: boolean, minTtlMs?: number }} opts  minTtlMs：剩餘效期不足時先換新的（下載大檔前使用）
 */
async function getToken(config, { force = false, minTtlMs = 0 } = {}) {
  const key = configKey(config)
  if (!force && cached && cached.configKey === key && cached.expiresAt > Date.now() + minTtlMs) return cached.token
  if (!pending) {
    pending = requestToken(config)
      .then((t) => {
        cached = t
        return t.token
      })
      .finally(() => {
        pending = null
      })
  }
  return pending
}

// ── 呼叫後端 ─────────────────────────────────────────

/**
 * 以 App 身份呼叫後端 API；收到 401 時重新換取 token 並重試一次
 * @param {string} method
 * @param {string} path  /api/factory 之後的路徑，例 /guest/slot
 * @returns {Promise<{ status: number, data: any }>}
 */
function requireConfig() {
  const config = getConfig()
  if (!config.base || !config.appId || !config.secret || !config.kioskId) {
    throw new FactoryError('尚未設定後端 API（FACTORY_API_BASE / FACTORY_APP_ID / FACTORY_APP_SECRET / FACTORY_KIOSK_ID）', {
      status: 503,
      errorCode: -2,
    })
  }
  return config
}

export async function callFactory(method, path, { query, body } = {}) {
  const config = requireConfig()

  // 訪客機編號 kiosk_id：GET／DELETE 放 query string，POST／PUT 放請求內容（後端只看對應的位置，不放標頭）；
  // 一律以本機設定為準，覆蓋瀏覽器傳來的同名參數
  const isRead = ['GET', 'HEAD', 'DELETE'].includes(String(method).toUpperCase())
  if (isRead) query = { ...(query || {}), kiosk_id: config.kioskId }
  else body = { ...(body && typeof body === 'object' && !Array.isArray(body) ? body : {}), kiosk_id: config.kioskId }

  const qs = new URLSearchParams()
  for (const [k, v] of Object.entries(query || {})) {
    if (v !== undefined && v !== null && v !== '') qs.append(k, String(v))
  }
  const url = `${config.base}/api/factory${path}${qs.size ? `?${qs}` : ''}`

  const send = async (force) => {
    const token = await getToken(config, { force })
    return fetchJson(url, {
      method,
      headers: { Authorization: `Bearer ${token}` },
      body,
      timeoutMs: config.timeoutMs,
    })
  }

  let res = await send(false)
  if (res.status === 401) {
    logger.info('Factory', `後端回應 401，重新換取 token 後重試：${method} ${path}`)
    cached = null
    res = await send(true)
  }
  return { status: res.status, data: res.data }
}

/**
 * 以 App 身份下載後端檔案（GET，回傳原始 Response，不解析 JSON），收到 401 時重新換取 token 並重試一次
 * 用於廣告素材下載（server/ads.js）：自動帶 kiosk_id（query string）
 * @param {string} path  /api/factory 之後的路徑，例 /advertisement/files/3
 * @param {{ query?: object, headers?: object, signal?: AbortSignal, minTokenTtlMs?: number }} opts
 * @returns {Promise<Response>}
 */
export async function factoryFetch(path, { query, headers = {}, signal, minTokenTtlMs = 0 } = {}) {
  const config = requireConfig()
  const qs = new URLSearchParams()
  for (const [k, v] of Object.entries({ ...(query || {}), kiosk_id: config.kioskId })) {
    if (v !== undefined && v !== null && v !== '') qs.append(k, String(v))
  }
  const url = `${config.base}/api/factory${path}?${qs}`

  const send = async (force) => {
    const token = await getToken(config, { force, minTtlMs: minTokenTtlMs })
    try {
      const res = await fetch(url, { headers: { ...headers, Authorization: `Bearer ${token}` }, signal })
      reportSuccess()
      return res
    } catch (err) {
      const timedOut = err?.name === 'TimeoutError' || err?.name === 'AbortError'
      reportFailure(timedOut ? '連線逾時' : err?.cause?.code || err.message)
      throw new FactoryError(timedOut ? '下載逾時' : `無法連線到後端：${err?.cause?.code || err.message}`, {
        status: timedOut ? 504 : 502,
        cause: err,
      })
    }
  }

  let res = await send(false)
  if (res.status === 401) {
    await res.body?.cancel().catch(() => {})
    cached = null
    res = await send(true)
  }
  return res
}

/** 錯誤是否為「連不到後端」（連線失敗、逾時），而非後端回應錯誤 */
export const isNetworkError = (err) => err instanceof FactoryError && (err.status === 502 || err.status === 504)

/**
 * 代理路由：掛在 /api/factory，只轉送白名單內的 API，原樣回傳後端狀態碼與 JSON
 * @param {object} opts
 * @param {ReturnType<typeof import('./offlineQueue.js').createOfflineQueue>} [opts.offlineQueue]
 *   離線暫存佇列。可暫存的 API（見 offlineQueue.js QUEUEABLE）在連不到後端時改存本機，
 *   回應 202 { status: true, data: { queued: true, queue_id } }，連線恢復後自動補送
 * @param {ReturnType<typeof import('./offlineData.js').createOfflineData>} [opts.offlineData]
 *   離線資料。連不到後端時優先由它以本機資料回應（查預約、證件櫃、無預約登記、報到；離場一律回錯誤請洽櫃台），
 *   不處理的才走離線暫存
 * @param {() => ({ getScan: Function, dropScan: Function } | null)} [opts.getScanner]
 *   證件掃描服務：報到（POST /guest/done）時依前端的 id_card 附上完整證號與證件影像（見 idcardFields.js）。
 *   離線報到、離線暫存一律不保存證件資料。
 */
export function createFactoryRouter({ offlineQueue, offlineData, getScanner } = {}) {
  const router = Router()

  router.use(async (req, res) => {
    if (!ALLOWED.has(`${req.method} ${req.path}`)) {
      return res.status(404).json({ status: false, error_code: 404, error_message: `API 不存在：${req.method} ${req.originalUrl}` })
    }
    const started = Date.now()
    // 證件資料：送後端的內容另外組（onlineBody），req.body 移除 id_card 後才交給離線處理與暫存
    let onlineBody = req.body
    let scanId = null
    if (req.method === 'POST' && req.path === '/guest/done') {
      const r = applyIdCardFields(req.body, getScanner?.())
      onlineBody = r.body
      scanId = r.scanId
      if (r.missing) logger.warning('Factory', '報到帶的證件掃描資料已過期或不存在，未附證號與證件影像')
      req.body = stripIdCard(req.body)
    }
    const queueable = offlineQueue?.canQueue(req.method, req.path)
    const queueIt = (reason) => {
      const job = offlineQueue.enqueue(req.method, req.path, req.body || {}, reason)
      logger.warning('Factory', `${req.method} ${req.path} 已暫存於本機，待連線恢復後同步（${reason}）`, { queue_id: job.id })
      res.status(202).json({ status: true, error_code: 0, data: { queued: true, queue_id: job.id } })
    }
    /** 以本機離線資料回應；不處理時回傳 false */
    const handleOffline = (reason) => {
      const r = offlineData?.handle(req.method, req.path, { query: req.query, body: req.body || {} })
      if (!r) return false
      logger.info('Factory', `${req.method} ${req.path} → ${r.status}（離線模式：${reason}）`)
      res.status(r.status).json(r.body)
      return true
    }

    // 離線新增的預約辦報到、感應離線樓層卡辦離場（提示洽櫃台）：不論是否連線都在本機處理（見 offlineData.js）
    if (offlineData?.mustHandleLocally(req.method, req.path, req.body) && handleOffline('離線資料')) return
    // 已知離線：直接以本機資料回應或存本機，不必等連線逾時
    if (!isOnline()) {
      if (handleOffline('離線中')) return
      if (queueable) return queueIt('離線中')
    }
    try {
      const r = await callFactory(req.method, req.path, {
        query: req.query,
        body: req.method === 'GET' ? undefined : onlineBody || {},
      })
      const level = r.status >= 500 ? 'error' : r.status >= 400 ? 'warning' : 'info'
      logger[level]('Factory', `${req.method} ${req.path} → ${r.status}（${Date.now() - started} ms）`, {
        ...(r.status >= 400 && { error_code: r.data?.error_code, error_message: r.data?.error_message, trace_id: r.data?.trace_id }),
      })
      if (r.status >= 200 && r.status < 300) {
        offlineData?.remember(req.method, req.path, r.data)
        if (scanId) getScanner?.()?.dropScan(scanId)
      }
      res.status(r.status).json(r.data)
    } catch (err) {
      if (isNetworkError(err)) {
        // 報到逾時：後端可能其實已完成報到並配發卡號，改走離線會發出第二張卡，維持回傳錯誤讓訪客重試
        const uncertainDone = req.method === 'POST' && req.path === '/guest/done' && err.status === 504
        if (!uncertainDone && handleOffline(err.message)) return
        if (queueable) return queueIt(err.message)
      }
      const status = err instanceof FactoryError ? err.status : 500
      logger.error('Factory', `${req.method} ${req.path} 失敗：${err.message}（${Date.now() - started} ms）`)
      res.status(status).json({ status: false, error_code: err.errorCode ?? -1, error_message: err.message })
    }
  })

  return router
}
