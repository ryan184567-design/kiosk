// 離線暫存佇列：連不到後端時，把「可事後補送」的請求存在本機，連線恢復後依序同步到後端
//
// 檔案（專案根目錄 data/，更新 dist/ 不會刪除）：
//   data/offline-queue.json   待同步的請求
//   data/offline-failed.json  同步時被後端拒絕（4xx，資料本身有問題、重送也不會成功）的請求，留存供人工處理
//
// 可暫存的 API（QUEUEABLE，畫面送來的請求連不到後端時原樣暫存）：
//   POST /guest/create  無預約登記（有離線資料時改由 server/offlineData.js 處理，見下）
// 離場不暫存：網路中斷期間的離場一律由後台手動處理（見 server/offlineData.js）。
// 另外由 server/offlineData.js 直接存入：
//   POST /guest/create/offline  離線新增的無預約登記（本機產生的離線單號）
//   POST /guest/done/offline    離線報到（本機配發的門禁卡號、證件櫃、報到時間）
// 依存入順序補送，同一張單的「新增」一定在「進場」之前。
//
// 同步規則：
//   - 依暫存順序逐筆送出；連不到後端（或後端 5xx / 401 / 429）就停下，保留剩下的，下次再試
//   - 後端回 2xx：移除；回其他 4xx：移到 offline-failed.json 並記錄錯誤
//   - 觸發時機：連線恢復時、服務啟動時、佇列有資料時每 60 秒
//   - 若原本的請求其實已送達後端只是回應逾時，補送可能造成重複（例如重複建立無預約登記），會在記錄中標示
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { logger } from './logger.js'
import { DATA_DIR, OFFLINE_FAILED_FILE, OFFLINE_QUEUE_FILE } from './paths.js'

export const QUEUEABLE = new Set(['POST /guest/create'])

const RETRY_MS = 60_000
/** offline-failed.json 最多保留幾筆（舊的捨棄） */
const MAX_FAILED = 500

function readJson(file) {
  try {
    const data = JSON.parse(fs.readFileSync(file, 'utf8'))
    return Array.isArray(data) ? data : []
  } catch (err) {
    if (err.code !== 'ENOENT') logger.error('Offline', `讀取 ${path.basename(file)} 失敗：${err.message}`)
    return []
  }
}

/** 先寫暫存檔再改名，避免寫到一半斷電造成檔案損毀 */
function writeJson(file, data) {
  fs.mkdirSync(DATA_DIR, { recursive: true })
  const tmp = `${file}.tmp`
  fs.writeFileSync(tmp, JSON.stringify(data, null, 2), 'utf8')
  fs.renameSync(tmp, file)
}

/**
 * @param {object} opts
 * @param {(method: string, path: string, opts: { body: any }) => Promise<{ status: number, data: any }>} opts.send  呼叫後端（callFactory）
 * @param {(err: any) => boolean} opts.isNetworkError  是否為連不到後端的錯誤
 * @param {() => boolean} opts.isOnline  目前是否可連線
 */
export function createOfflineQueue({ send, isNetworkError, isOnline }) {
  let jobs = readJson(OFFLINE_QUEUE_FILE)
  let failedCount = readJson(OFFLINE_FAILED_FILE).length
  let flushing = null
  let timer = null
  let lastError = ''
  let lastSyncAt = null
  const listeners = new Set()

  const save = () => writeJson(OFFLINE_QUEUE_FILE, jobs)
  const notify = () => {
    const status = getStatus()
    for (const fn of listeners) fn(status)
  }

  function getStatus() {
    return { pending: jobs.length, failed: failedCount, lastError, lastSyncAt, flushing: !!flushing }
  }

  function moveToFailed(job, status, data) {
    const failed = readJson(OFFLINE_FAILED_FILE)
    failed.push({ ...job, failedAt: new Date().toISOString(), responseStatus: status, response: data })
    const kept = failed.slice(-MAX_FAILED)
    writeJson(OFFLINE_FAILED_FILE, kept)
    failedCount = kept.length
  }

  async function flushNow() {
    while (jobs.length) {
      const job = jobs[0]
      job.attempts = (job.attempts || 0) + 1
      let r
      try {
        r = await send(job.method, job.path, { body: job.body })
      } catch (err) {
        job.lastError = err.message
        lastError = err.message
        save()
        if (!isNetworkError(err)) logger.error('Offline', `同步暫存請求失敗：${job.method} ${job.path}：${err.message}`, { id: job.id })
        return
      }

      const ok = r.status >= 200 && r.status < 300 && r.data?.status !== false
      if (ok) {
        jobs.shift()
        save()
        lastError = ''
        lastSyncAt = new Date().toISOString()
        logger.info('Offline', `已同步暫存請求：${job.method} ${job.path}（暫存於 ${job.createdAt}，第 ${job.attempts} 次）`, {
          id: job.id,
          ...(job.uncertain && { note: '原請求為逾時，可能重複送出' }),
        })
        notify()
        continue
      }

      const msg = r.data?.error_message || `HTTP ${r.status}`
      // 認證、頻率限制、後端錯誤：稍後重試
      if (r.status === 401 || r.status === 429 || r.status >= 500) {
        job.lastError = msg
        lastError = msg
        save()
        logger.warning('Offline', `同步暫存請求暫時失敗，稍後重試：${job.method} ${job.path}：${msg}`, { id: job.id })
        return
      }
      // 其他 4xx：資料有問題，重送也不會成功
      jobs.shift()
      save()
      moveToFailed(job, r.status, r.data)
      lastError = msg
      logger.error('Offline', `暫存請求被後端拒絕，已移到 offline-failed.json：${job.method} ${job.path}：${msg}`, {
        id: job.id,
        status: r.status,
        trace_id: r.data?.trace_id,
        body: job.body,
      })
      notify()
    }
  }

  /** 依序同步所有暫存請求（同一時間只有一輪） */
  function flush() {
    if (flushing) return flushing
    if (!jobs.length) return Promise.resolve(getStatus())
    flushing = flushNow()
      .catch((err) => logger.error('Offline', `同步暫存請求發生錯誤：${err.message}`))
      .finally(() => {
        flushing = null
        notify()
      })
      .then(getStatus)
    notify()
    return flushing
  }

  return {
    canQueue: (method, p) => QUEUEABLE.has(`${String(method).toUpperCase()} ${p}`),

    /** 存入佇列；reason 為連線失敗原因（逾時的請求標記 uncertain，後端可能其實已收到） */
    enqueue(method, p, body, reason = '') {
      const job = {
        id: crypto.randomUUID(),
        method: String(method).toUpperCase(),
        path: p,
        body,
        createdAt: new Date().toISOString(),
        attempts: 0,
        reason,
        uncertain: /逾時/.test(reason),
      }
      jobs.push(job)
      save()
      notify()
      return job
    },

    flush,
    getStatus,

    /** 訂閱狀態變更，回傳取消訂閱的函式 */
    onChange(fn) {
      listeners.add(fn)
      return () => listeners.delete(fn)
    },

    start() {
      if (jobs.length) logger.info('Offline', `有 ${jobs.length} 筆離線暫存的請求待同步`)
      timer = setInterval(() => {
        if (jobs.length && isOnline()) flush()
      }, RETRY_MS)
      if (isOnline()) flush()
      return this
    },
    stop() {
      clearInterval(timer)
    },
  }
}
