// 後端連線狀態偵測：判斷訪客機目前能否連到後端（FACTORY_API_BASE）
//
// 判斷來源：
//   1. 每次呼叫後端的結果（server/factoryApi.js 回報）：收到任何 HTTP 回應 = 連線正常；連不上 / 逾時 = 離線
//   2. 定時探測 `${FACTORY_API_BASE}/up`（Laravel 健康檢查）：連線正常時每 30 秒、離線時每 5 秒
//      只看「有沒有收到 HTTP 回應」，不看狀態碼（後端回 500 也代表網路是通的）
//
// 尚未設定後端網址時視為「未設定」（configured: false），不判定為離線，以免開發時畫面被擋住。
// 狀態變更時通知訂閱者（server/index.js 以 socket 廣播 network:status 給畫面）。
import { logger } from './logger.js'

const ONLINE_PROBE_MS = 30_000
const OFFLINE_PROBE_MS = 5_000
const PROBE_TIMEOUT_MS = 5_000
/** 連續失敗幾次才判定離線（避免單次逾時就擋住畫面） */
const FAIL_THRESHOLD = 2

const baseUrl = () =>
  String(process.env.FACTORY_API_BASE || '')
    .trim()
    .replace(/\/+$/, '')

const state = {
  configured: !!baseUrl(),
  online: true,
  since: new Date().toISOString(),
  lastError: '',
  checkedAt: null,
}
let failures = 0
let timer = null
let probing = null
const listeners = new Set()

function emitChange() {
  for (const fn of listeners) {
    try {
      fn(getNetworkStatus())
    } catch (err) {
      logger.error('Network', `狀態通知失敗：${err.message}`)
    }
  }
}

function setOnline(online, error = '') {
  state.checkedAt = new Date().toISOString()
  const configured = !!baseUrl()
  const configChanged = configured !== state.configured
  state.configured = configured
  if (online) failures = 0
  if (state.online === online && !configChanged) {
    if (!online) state.lastError = error
    return
  }
  state.online = online
  state.since = state.checkedAt
  state.lastError = online ? '' : error
  if (online) logger.info('Network', '後端連線已恢復')
  else logger.warning('Network', `無法連線到後端，訪客機進入離線狀態：${error}`)
  emitChange()
  schedule()
}

/** 呼叫後端成功收到 HTTP 回應（任何狀態碼） */
export function reportSuccess() {
  setOnline(true)
}

/** 呼叫後端時連線失敗或逾時 */
export function reportFailure(error) {
  failures += 1
  if (failures >= FAIL_THRESHOLD || !state.online) setOnline(false, String(error || '連線失敗'))
  else probe() // 第一次失敗：立即探測確認，不必等下一輪
}

/** 探測一次後端是否可連線 */
export function probe() {
  if (probing) return probing
  const base = baseUrl()
  if (!base) {
    failures = 0
    state.configured = false
    if (!state.online) setOnline(true)
    return Promise.resolve(getNetworkStatus())
  }
  probing = fetch(`${base}/up`, { method: 'HEAD', cache: 'no-store', signal: AbortSignal.timeout(PROBE_TIMEOUT_MS) })
    .then(() => reportSuccess())
    .catch((err) => {
      const msg = err?.name === 'TimeoutError' ? '連線逾時' : err?.cause?.code || err?.message || '連線失敗'
      failures += 1
      if (failures >= FAIL_THRESHOLD || !state.online) setOnline(false, msg)
    })
    .then(() => getNetworkStatus())
    .finally(() => {
      probing = null
    })
  return probing
}

function schedule() {
  if (!timer) return
  clearInterval(timer)
  timer = setInterval(probe, state.online ? ONLINE_PROBE_MS : OFFLINE_PROBE_MS)
}

export function getNetworkStatus() {
  return { ...state }
}

export const isOnline = () => state.online

/** 訂閱狀態變更，回傳取消訂閱的函式 */
export function onNetworkChange(fn) {
  listeners.add(fn)
  return () => listeners.delete(fn)
}

export function startNetworkMonitor() {
  if (timer) return
  timer = setInterval(probe, ONLINE_PROBE_MS)
  probe()
}

export function stopNetworkMonitor() {
  clearInterval(timer)
  timer = null
}
