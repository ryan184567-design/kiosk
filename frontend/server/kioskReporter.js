// 訪客機狀態回報：定時心跳＋硬體故障即時回報（後端 /api/factory/guest/kiosk/*，再由後端上報看板）
//
// 由本機服務執行，不依賴瀏覽器畫面是否開著：
//   - 每 30 秒偵測一次印表機（./printer/status.js），掃描器狀態變更時立即重新判斷
//   - 故障有變動時：新發生的送 fault（occurred）、恢復的送 fault（resolved）；全部恢復時送 SYSTEM_OK
//   - 每 30 秒送一次心跳，faults 帶「已成功回報給後端」的故障清單
//
// 為什麼先送 fault 再送心跳、心跳只帶已回報的故障：後端只有在 fault 接口讓狀態「有變動」時才上報看板 device_fault；
// 若心跳先把新故障寫進去，之後的 fault 會被當成重複回報，看板就收不到即時故障通知。
// fault 送失敗時保留差異，下一輪（30 秒後）再補送。
//
// 設定沿用 server/factoryApi.js 的 FACTORY_*（含 FACTORY_KIOSK_ID）；沒設定完整時不回報（只記一次 log）。
// App 需要授權 scope：guest.kiosk.heartbeat、guest.kiosk.fault。
import { callFactory } from './factoryApi.js'
import { logger } from './logger.js'
import { checkPrinterStatus, PRINTER_DISCONNECTED, PRINTER_PAPER_OUT } from './printer/status.js'

export const ID_SCANNER_DISCONNECTED = 'ID_SCANNER_DISCONNECTED'
const SYSTEM_OK = 'SYSTEM_OK'

/** 心跳間隔（後端以 1 分鐘沒回報判定離線，30 秒可容許漏一次） */
const HEARTBEAT_MS = 30_000
/** 啟動後等多久才第一次回報：讓掃描器先完成連線，避免把「初始化中」誤報成故障 */
const FIRST_DELAY_MS = 10_000
/** 掃描器初始化失敗的原因中，代表「無法使用」的錯誤碼（OCCUPIED 被其他程式佔用也算，因訪客無法掃描） */
const SCANNER_DOWN = (st) => st && st.type === 'plustek' && !st.ready && !!st.errorCode

const FAULT_TEXT = {
  [PRINTER_PAPER_OUT]: '熱敏出單機缺紙',
  [PRINTER_DISCONNECTED]: '熱敏出單機連接故障',
  [ID_SCANNER_DISCONNECTED]: '身份證掃描器連接故障',
}

const pad = (n) => String(n).padStart(2, '0')
const nowText = () => {
  const d = new Date()
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

/**
 * @param {object} opts
 * @param {() => object | null} opts.getScannerStatus  取得掃描器目前狀態（idscanner getStatus()）
 */
export function createKioskReporter({ getScannerStatus }) {
  /** 目前偵測到的故障：fault_code → occurred_at */
  const current = new Map()
  /** 已成功回報給後端的故障；null = 剛啟動，還不知道後端記錄的狀態 */
  let reported = null
  let printerFaults = []
  let printerDetail = ''
  let timer = null
  let firstTimer = null
  let queue = Promise.resolve()
  // 記錄用：同樣的錯誤只在狀態轉換時記一次，避免每 30 秒洗 log
  let lastError = ''
  let configWarned = false

  /** 依最新的印表機、掃描器狀態重算故障清單（已存在的保留原本的發生時間） */
  function evaluate() {
    const scanner = getScannerStatus()
    const codes = new Set(printerFaults)
    if (SCANNER_DOWN(scanner)) codes.add(ID_SCANNER_DISCONNECTED)

    for (const code of [...current.keys()]) {
      if (!codes.has(code)) current.delete(code)
    }
    for (const code of codes) {
      if (!current.has(code)) {
        current.set(code, nowText())
        const why = code === ID_SCANNER_DISCONNECTED ? scanner?.error : printerDetail
        logger.warning('Kiosk', `偵測到故障：${FAULT_TEXT[code]}${why ? `（${why}）` : ''}`)
      }
    }
  }

  async function post(path, body) {
    const r = await callFactory('POST', path, { body })
    if (r.status === 200 && r.data?.status !== false) return r.data
    const err = new Error(r.data?.error_message || `HTTP ${r.status}`)
    err.status = r.status
    throw err
  }

  const sendFault = (code, status, occurredAt) =>
    post('/guest/kiosk/fault', { fault_code: code, fault_status: status, occurred_at: occurredAt })

  /** 把目前故障與已回報的差異送給後端 */
  async function syncFaults() {
    if (reported === null) {
      // 剛啟動：後端可能還留著上次的故障。沒有故障就送 SYSTEM_OK（後端有變動才會通知看板），有故障就逐一送 occurred
      if (current.size === 0) {
        await sendFault(SYSTEM_OK, 'resolved', nowText())
      } else {
        for (const [code, at] of current) await sendFault(code, 'occurred', at)
      }
      reported = new Map(current)
      return
    }

    for (const [code, at] of current) {
      if (reported.has(code)) continue
      await sendFault(code, 'occurred', at)
      reported.set(code, at)
      logger.info('Kiosk', `已回報故障：${FAULT_TEXT[code]}`)
    }

    const resolved = [...reported.keys()].filter((code) => !current.has(code))
    if (!resolved.length) return
    if (current.size === 0) {
      await sendFault(SYSTEM_OK, 'resolved', nowText())
      reported.clear()
      logger.info('Kiosk', '已回報：所有故障均已排除（SYSTEM_OK）')
      return
    }
    for (const code of resolved) {
      await sendFault(code, 'resolved', nowText())
      reported.delete(code)
      logger.info('Kiosk', `已回報故障恢復：${FAULT_TEXT[code]}`)
    }
  }

  async function sendHeartbeat() {
    const faults = [...(reported ?? new Map())].map(([fault_code, occurred_at]) => ({ fault_code, occurred_at }))
    await post('/guest/kiosk/heartbeat', { faults })
  }

  /** 送出：依序執行（同一時間只有一輪），失敗只記 log，下一輪自動補送 */
  function sync({ heartbeat }) {
    queue = queue.then(async () => {
      try {
        await syncFaults()
        if (heartbeat) await sendHeartbeat()
        if (lastError) logger.info('Kiosk', '狀態回報已恢復正常')
        lastError = ''
        configWarned = false
      } catch (err) {
        // 尚未設定後端（503）：不視為錯誤，只提醒一次
        if (err.status === 503 || /尚未設定後端/.test(err.message)) {
          if (!configWarned) logger.warning('Kiosk', `未回報訪客機狀態：${err.message}`)
          configWarned = true
          return
        }
        const msg = err.status === 403 ? `${err.message}（App 需授權 guest.kiosk.heartbeat、guest.kiosk.fault）` : err.message
        if (msg !== lastError) logger.error('Kiosk', `訪客機狀態回報失敗：${msg}`)
        lastError = msg
      }
    })
    return queue
  }

  async function tick() {
    try {
      const r = await checkPrinterStatus()
      if (r) {
        printerFaults = r.faults
        printerDetail = r.detail
      }
    } catch (err) {
      logger.warning('Kiosk', `印表機狀態偵測失敗：${err.message}`)
    }
    evaluate()
    await sync({ heartbeat: true })
  }

  return {
    start() {
      firstTimer = setTimeout(() => {
        tick()
        timer = setInterval(tick, HEARTBEAT_MS)
      }, FIRST_DELAY_MS)
      logger.info('Kiosk', `訪客機狀態回報已啟動（每 ${HEARTBEAT_MS / 1000} 秒心跳）`)
      return this
    },
    stop() {
      clearTimeout(firstTimer)
      clearInterval(timer)
    },
    /** 掃描器狀態變更：立即重新判斷，故障有變動就馬上回報（不等下一次心跳） */
    onScannerStatus() {
      if (!timer) return // 還在啟動等待期
      const before = [...current.keys()].join(',')
      evaluate()
      if ([...current.keys()].join(',') !== before) sync({ heartbeat: false })
    },
    /** 列印失敗：立即重新偵測印表機 */
    onPrintFailed() {
      if (timer) tick()
    },
    /** 目前狀態（櫃台畫面／除錯用） */
    getStatus() {
      return {
        faults: [...current].map(([fault_code, occurred_at]) => ({ fault_code, occurred_at, message: FAULT_TEXT[fault_code] })),
        lastError,
      }
    },
  }
}
