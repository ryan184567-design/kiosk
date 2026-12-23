// 正式環境服務：提供 vite build 後的 dist 靜態檔案，並支援 Vue Router history 模式
// 同時提供櫃台 / 訪客螢幕即時同步（socket.io，見 server/realtime.js）
import dotenv from 'dotenv'
import express from 'express'
import fs from 'node:fs'
import http from 'node:http'
import https from 'node:https'
import os from 'node:os'
import path from 'node:path'
import { attachRealtime } from './realtime.js'
import { loadCertificate, readHttpsConfig } from './https.js'
import { readRemoteConfig, remoteAccessMiddleware } from './remoteAccess.js'
import { printBadge } from './printer/index.js'
import { createSettingsRouter } from './settingsRoutes.js'
import { getScanner, startScanner } from './idscanner/index.js'
import { getClientConfig } from './envSettings.js'
import { callFactory, createFactoryRouter, isNetworkError } from './factoryApi.js'
import { createKioskReporter } from './kioskReporter.js'
import { logger, writeLog } from './logger.js'
import { ENV_FILE, PUBLIC_DIR } from './paths.js'
import { getNetworkStatus, isOnline, onNetworkChange, probe, startNetworkMonitor, stopNetworkMonitor } from './network.js'
import { createOfflineQueue } from './offlineQueue.js'
import { createOfflineData } from './offlineData.js'
import { ADS_FILES_DIR, createAdsSync } from './ads.js'

// 以專案根目錄的 .env 為準（不受啟動時所在目錄影響；打包後同樣讀 dist/ 上一層的 .env）
dotenv.config({ path: ENV_FILE, quiet: true })
// 只對外提供網頁檔目錄（dist/public），dist/server.mjs 等伺服器檔案不會被下載
const distDir = PUBLIC_DIR
const indexHtml = path.join(distDir, 'index.html')

const HOST = process.env.HOST || '0.0.0.0'
const PORT = Number(process.env.PORT) || 3000
// 對外顯示的主機 IP / 網域（僅影響啟動訊息顯示的網址，不影響監聽）
const PUBLIC_HOST = (process.env.PUBLIC_HOST || '').trim()

// 沒有 dist 時（例如開發模式搭配 npm run dev）只提供 socket 與 /health
const hasDist = fs.existsSync(indexHtml)
if (!hasDist) {
  console.warn(`[visitor-front] ${indexHtml} not found`)
  console.warn('[visitor-front] Static files disabled. Run "npm run build" for production.')
}

const app = express()
app.disable('x-powered-by')

// 其他電腦的連線限制：本機永遠允許；其他電腦依 REMOTE_ACCESS / REMOTE_ALLOW_IPS（見 server/remoteAccess.js）
app.use(remoteAccessMiddleware)

app.get('/health', (req, res) => {
  res.json({ status: 'ok', time: new Date().toISOString() })
})

// 列印訪客證到 POS 印表機（設定見 server/printer/index.js）
app.post('/api/print/badge', express.json(), async (req, res) => {
  const { qrContent, badgeNo, locker, printedAt, copy, total } = req.body || {}
  try {
    const r = await printBadge({ qrContent, badgeNo, locker, printedAt, copy, total })
    res.json({ ok: true, type: r.type })
  } catch (err) {
    logger.error('Printer', `列印失敗：${err.message}`, { qrContent, badgeNo, locker, copy, total })
    kioskReporter.onPrintFailed()
    res.status(err.status || 500).json({ ok: false, message: err.message })
  }
})

// 證件掃描（手動 / 重試；自動掃描結果經 socket 送到訪客螢幕，見 server/idscanner）
const SCAN_ERROR_STATUS = {
  OFFLINE: 503,
  NO_DEVICE: 503,
  NO_SOURCE: 503,
  OCCUPIED: 503,
  BAD_STATE: 503,
  BUSY: 409,
  NOT_READY: 409,
  TIMEOUT: 504,
  NO_DATA: 422,
}
app.post('/api/idcard/scan', express.json(), async (req, res) => {
  try {
    // docType：訪客在身份驗證頁選擇的證件類型（twid / passport），未帶則沿用目前設定
    const card = await getScanner().scanNow(req.body?.docType)
    res.json({ ok: true, card })
  } catch (err) {
    res
      .status(SCAN_ERROR_STATUS[err.code] || 500)
      .json({ ok: false, code: err.code || 'SCANNER_ERROR', message: err.message })
  }
})
app.get('/api/idcard/status', (req, res) => res.json({ ok: true, ...getScanner().getStatus() }))

// 訪客機狀態回報（心跳＋故障，見 server/kioskReporter.js）：查看目前偵測到的故障
const kioskReporter = createKioskReporter({ getScannerStatus: () => getScanner()?.getStatus() ?? null })
app.get('/api/kiosk/status', (req, res) => res.json({ ok: true, ...kioskReporter.getStatus() }))

// 系統設定（櫃台螢幕 /staff 的設定介面，直接修改 .env；見 server/settingsRoutes.js）
let io
app.use('/api/settings', createSettingsRouter({ getIo: () => io }))

// 前端記錄寫入檔案（logs/visitor-YYYY-MM-DD.log，見 server/logger.js）
const MAX_LOG_ENTRIES = 100
app.post('/api/log', express.json({ limit: '512kb' }), (req, res) => {
  const { source, entries } = req.body || {}
  if (!Array.isArray(entries)) return res.status(400).json({ ok: false })
  const src = ['visitor', 'staff'].includes(source) ? source : 'client'
  for (const e of entries.slice(0, MAX_LOG_ENTRIES)) {
    writeLog({
      level: e?.level,
      source: src,
      channel: String(e?.channel || 'App').slice(0, 30),
      message: String(e?.message ?? '').slice(0, 2000),
      context: e?.context,
      time: e?.time,
    })
  }
  res.status(204).end()
})

// 離線暫存佇列：連不到後端時，無預約登記、離場先存本機，連線恢復後補送（見 server/offlineQueue.js）
const offlineQueue = createOfflineQueue({ send: callFactory, isNetworkError, isOnline })

// 離線資料：連線時下載當日預約單、證件櫃、樓層與公司；離線時以本機資料報到 / 登記（見 server/offlineData.js）
const offlineData = createOfflineData({ send: callFactory, queue: offlineQueue, isOnline })

/** 先補送暫存資料，再重新下載離線資料（離線期間的報到同步後，下載的資料才會是最新） */
const syncAfterOnline = () =>
  offlineQueue
    .flush()
    .catch(() => {})
    .then(() => offlineData.refresh())

// 後端連線狀態＋離線暫存數量＋離線資料（畫面據此切換離線模式，見 src/components/OfflineOverlay.vue）
const networkPayload = () => ({ ...getNetworkStatus(), queue: offlineQueue.getStatus(), offlineData: offlineData.getStatus() })
app.get('/api/network/status', (req, res) => res.json({ ok: true, ...networkPayload() }))
app.post('/api/network/check', async (req, res) => {
  await probe()
  if (isOnline()) syncAfterOnline()
  res.json({ ok: true, ...networkPayload() })
})

// 廣告：本機播放清單與素材（素材由本機服務從後端下載到 data/ads，見 server/ads.js）
const adsSync = createAdsSync({ onUpdated: (p) => io?.emit('ads:updated', { version: p.version }) })
app.get('/api/ads/playlist', (req, res) => {
  res.set('Cache-Control', 'no-store')
  res.json({ ok: true, ...adsSync.getPlaylist() })
})
// 素材檔名含 sha256，內容不會變，可長期快取；支援 Range（影片拖曳 / 續播）
app.use('/ads-media', express.static(ADS_FILES_DIR, { immutable: true, maxAge: '30d', fallthrough: false, index: false }))

// 後端訪客機 API 代理（本機保管 App 密鑰並換取 token，見 server/factoryApi.js）
app.use('/api/factory', express.json(), createFactoryRouter({ offlineQueue, offlineData, getScanner }))

// 不存在的 API 回傳 JSON 404（不要落到 SPA fallback 回傳 index.html）
app.use('/api', (req, res) => res.status(404).json({ ok: false, message: `API 不存在：${req.method} ${req.originalUrl}` }))

// 前端執行時設定（VITE_*）注入 index.html：修改 .env 後重新整理即生效，不需重新 build
function renderIndex() {
  const json = JSON.stringify(getClientConfig()).replace(/</g, '\\u003c')
  return fs
    .readFileSync(indexHtml, 'utf8')
    .replace('</head>', `<script>window.__APP_CONFIG__=${json}</script></head>`)
}

if (hasDist) {
  // 帶 hash 的打包資源可長期快取；找不到的檔案直接回 404（不回傳 index.html，避免錯誤原因被掩蓋）
  app.use(
    '/assets',
    express.static(path.join(distDir, 'assets'), {
      immutable: true,
      maxAge: '1y',
      fallthrough: false,
    }),
  )
  app.use(express.static(distDir, { index: false }))

  // SPA fallback：其餘 GET 請求一律回傳 index.html（不快取）
  app.use((req, res, next) => {
    if (req.method !== 'GET' && req.method !== 'HEAD') return next()
    res.set('Cache-Control', 'no-cache')
    res.type('html').send(renderIndex())
  })
}

// 錯誤處理（例如 /assets 找不到檔案）
// eslint-disable-next-line no-unused-vars -- Express 依參數數量（4 個）判斷為錯誤處理中介層
app.use((err, _req, res, next) => {
  if (res.headersSent) return next(err)
  res.status(err.status || err.statusCode || 500).send(err.status === 404 ? 'Not Found' : 'Error')
})

// HTTPS（見 server/https.js）：啟用且憑證可讀取時，所有網頁、API、即時同步都走 https（本機也是）；
// http 只留在 127.0.0.1 提供 /health（啟動 / 重啟腳本的健康檢查），其他請求轉到 https://localhost:<HTTPS_PORT>
// 憑證有問題時退回只提供 http
const httpsConfig = readHttpsConfig()
let tlsCert = null
if (httpsConfig.enabled) {
  const r = loadCertificate(httpsConfig)
  if (r.ok) tlsCert = r
  else logger.error('App', `HTTPS 未啟用，只提供 http：${r.reason}`)
}
const HTTP_HOST = tlsCert ? '127.0.0.1' : HOST
const isAnyHost = HOST === '0.0.0.0' || HOST === '::'

// 啟用 HTTPS 時的 http：只回應 /health，其他一律 308 轉到 https（不經過任何 API，不會有明文資料）
const redirectApp = (req, res) => {
  if (req.url === '/health' || req.url.startsWith('/health?')) {
    res.writeHead(200, { 'Content-Type': 'application/json' })
    return res.end(JSON.stringify({ status: 'ok', time: new Date().toISOString(), https: httpsConfig.port }))
  }
  res.writeHead(308, { Location: `https://localhost:${httpsConfig.port}${req.url}` })
  res.end()
}

const onHttpListening = () => {
  console.log(`[visitor-front] ${new Date().toISOString()} server started (bind ${HTTP_HOST}:${PORT})`)
  if (tlsCert) {
    console.log(`  http://127.0.0.1:${PORT} 只提供 /health，其他請求轉到 https`)
  } else {
    // 0.0.0.0 / :: 只是「監聽所有網卡」，瀏覽器無法直接開啟，改列出可訪問的網址
    const localHost = isAnyHost ? 'localhost' : HOST
    console.log(`  Local:   http://${localHost}:${PORT}`)
    console.log(`  Staff:   http://${localHost}:${PORT}/staff  （櫃台螢幕）`)
    printNetworkUrls('http', PORT)
  }
  writeLog({
    level: 'info',
    channel: 'App',
    message: `服務啟動 http ${HTTP_HOST}:${PORT}${tlsCert ? `、https ${HOST}:${httpsConfig.port}` : ''}`,
    context: { hasDist, remoteAccess: readRemoteConfig().enabled },
  })
}

const server = http.createServer(tlsCert ? redirectApp : app).listen(PORT, HTTP_HOST, onHttpListening)

let httpsServer = null
if (tlsCert) {
  httpsServer = https.createServer({ cert: tlsCert.cert, key: tlsCert.key }, app)
  httpsServer.listen(httpsConfig.port, HOST, () => {
    console.log(`[visitor-front] https started (bind ${HOST}:${httpsConfig.port})`)
    console.log(`  Local:   https://localhost:${httpsConfig.port}`)
    console.log(`  Staff:   https://localhost:${httpsConfig.port}/staff  （櫃台螢幕）`)
    if (tlsCert.info) console.log(`  憑證:    ${tlsCert.info}`)
    printNetworkUrls('https', httpsConfig.port)
    logger.info('App', `HTTPS 已啟用 ${HOST}:${httpsConfig.port}`, { cert: tlsCert.info })
  })
  httpsServer.on('error', (err) => {
    // https 啟動失敗（例如埠號被占用）：本機 http 改為正常提供服務，避免訪客機無法使用
    console.error('[visitor-front] https failed to start:', err.message)
    logger.error('App', `HTTPS 啟動失敗（${httpsConfig.port}）：${err.message}；本機改用 http://localhost:${PORT}`)
    server.removeListener('request', redirectApp)
    server.on('request', app)
    io?.attach(server)
  })
}

/** 列出其他電腦可用的網址 */
function printNetworkUrls(scheme, port) {
  if (!readRemoteConfig().enabled) {
    console.log('  Network: 未開放其他電腦連線（REMOTE_ACCESS=off）')
    return
  }
  if (PUBLIC_HOST) console.log(`  Network: ${scheme}://${PUBLIC_HOST}:${port}`)
  else if (isAnyHost) for (const ip of getLanIPs()) console.log(`  Network: ${scheme}://${ip}:${port}`)
  else console.log(`  Network: ${scheme}://${HOST}:${port}`)
}

// 即時同步：啟用 HTTPS 時只接在 https（http 只做轉址），否則接在 http
io = attachRealtime(httpsServer || server, { getNetworkStatus: networkPayload })

// 後端連線狀態、離線暫存數量變更時廣播給所有畫面；連線恢復時立即補送暫存資料、同步廣告
onNetworkChange((status) => {
  io.emit('network:status', networkPayload())
  if (status.online) {
    syncAfterOnline()
    adsSync.sync()
  }
})
offlineQueue.onChange(() => io.emit('network:status', networkPayload()))
offlineData.onChange(() => io.emit('network:status', networkPayload()))
startNetworkMonitor()
offlineQueue.start()
offlineData.start()
adsSync.start()

// 證件掃描器：狀態廣播給所有畫面，掃描過程與結果送到訪客螢幕（個資只含遮罩後證號）
startScanner({
  onStatus: (status) => {
    io.emit('scanner:status', status)
    kioskReporter.onScannerStatus()
  },
  onScanning: () => io.to('visitor').emit('idcard:scanning'),
  onResult: (card) => io.to('visitor').emit('idcard:result', { card }),
  onError: (err) => io.to('visitor').emit('idcard:error', { code: err.code || 'SCANNER_ERROR', message: err.message }),
})

// 每 30 秒給後端心跳，印表機／掃描器故障有變動時即時回報（後端再上報看板）
kioskReporter.start()

function getLanIPs() {
  return Object.values(os.networkInterfaces())
    .flat()
    .filter((i) => i && i.family === 'IPv4' && !i.internal)
    .map((i) => i.address)
}

server.on('error', (err) => {
  console.error('[visitor-front] failed to start:', err.message)
  writeLog({ level: 'error', channel: 'App', message: `服務啟動失敗：${err.message}` })
  setTimeout(() => process.exit(1), 100)
})

const shutdown = (signal) => {
  console.log(`[visitor-front] received ${signal}, shutting down`)
  writeLog({ level: 'info', channel: 'App', message: `服務停止（${signal}）` })
  kioskReporter.stop()
  stopNetworkMonitor()
  offlineQueue.stop()
  offlineData.stop()
  adsSync.stop()
  httpsServer?.close()
  server.close(() => process.exit(0))
  setTimeout(() => process.exit(0), 5000).unref()
}
process.on('SIGINT', () => shutdown('SIGINT'))
process.on('SIGTERM', () => shutdown('SIGTERM'))
