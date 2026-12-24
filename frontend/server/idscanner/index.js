// 證件掃描器服務（Plustek WebFXScan）
//
// .env 設定（櫃台「系統設定」→ 證件掃描器，修改後需重新啟動服務）：
//   SCANNER_TYPE            mock（預設，模擬資料）| plustek（Plustek WebFXScan 服務）
//   SCANNER_HOST / PORT     WebFXScan 服務位址，預設 127.0.0.1:17778
//   SCANNER_DEVICE          裝置名稱，留空 = 第一台
//   SCANNER_SOURCE          掃描來源，留空 = 依裝置能力自動選擇（例 Sheetfed-Front；A62 等攝影機式為 Camera）
//   SCANNER_RECOGNIZE_TYPE  預設證件類型：twid（台灣身分證，預設）| insurance（健保卡）| passport（護照 MRZ）
//                           訪客可在身份驗證頁切換證件類型（DOC_TYPES），掃描前以 LibWFX_SetProperty 切換 recognize-type
//   SCANNER_TIMEOUT         單次掃描逾時秒數，預設 30
//   SCANNER_POLL_INTERVAL   攝影機式裝置偵測證件的試掃間隔（毫秒），預設 1500
//
// 流程（對照 SDK DemoCode/WebFXScan）：連線 → LibWFX_Init → 取得裝置 → 取得來源 → LibWFX_SetProperty
//   自動掃描：訪客在身份驗證頁時 arm()
//     ‧ 進紙式（Sheetfed / ADF）：設定 autoscan，插入證件時服務送出 event_code 7 → 送出 LibWFX_AsynchronizeScan
//     ‧ 攝影機式（Camera，例 A62）：沒有放入事件，改為定時送出 LibWFX_AsynchronizeScan 輪詢；
//       未放證件時回覆 LIBWFX_ERRCODE_PAPER_NOT_READY（16），靜默略過；完成一次掃描後暫停，直到再次 arm()
//     → LIBWFX_NOTIFY_IMAGE_DONE（辨識資料）→ LIBWFX_NOTIFY_END → 解析結果
//   手動掃描：scanNow()（重試按鈕）
// 個資：完整證號與證件影像（LIBWFX_NOTIFY_IMAGE_DONE 的 message.base64，JPG）只暫存在本機服務記憶體，
//   送到瀏覽器與寫入記錄的只有 { name, idNumber（遮罩）, docType, scanId }。
//   報到（POST /guest/done）時前端帶 scanId，由本機代理取出完整資料送後端（見 server/idcardFields.js），
//   報到成功即清除；未使用的掃描資料 SCAN_TTL_MS 後自動清除。
import { randomUUID } from 'node:crypto'
import { logger } from '../logger.js'
import {
  ERR_PAPER_NOT_READY,
  WebFxScanClient,
  WebFxScanError,
  fallbackSources,
  sourcesFromCapability,
} from './webfxscan.js'
import { describeKeys, normalizeIdCard } from './parse.js'

const EVENT_PAPER_READY = 7 // 偵測到紙張 / 證件，應開始掃描
const SCAN_TTL_MS = 15 * 60 * 1000 // 掃描資料保留時間（訪客掃描後到報到完成的上限）
const SCAN_MAX = 5 // 最多保留幾筆（訪客重掃、放棄流程時的舊資料）
const SCAN_ATTEMPTS = 3 // 辨識不完整時，同一次掃描最多拍幾次（含第一次）
const RETRY_DELAY_MS = 800 // 自動重掃前等待證件放穩
const ERR_SERVER_OCCUPIED = 1014 // LIBWFX_ERRCODE_SERVER_OCCUPIED：掃描服務已有其他用戶端在使用

/** 訪客可選的證件類型（WebFXScan recognize-type） */
export const DOC_TYPES = ['twid', 'insurance', 'passport'] // 身分證、健保卡、護照
/** 證件類型對應的額外掃描參數：passport-viz 讓台灣護照多回傳中文姓名 NativeName（需安裝 Plustek OCR） */
const DOC_TYPE_PROPS = { passport: { 'passport-viz': true } }

export function readScannerConfig(env = process.env) {
  const type = String(env.SCANNER_TYPE || 'mock').toLowerCase() === 'plustek' ? 'plustek' : 'mock'
  return {
    type,
    host: (env.SCANNER_HOST || '127.0.0.1').trim(),
    port: Number(env.SCANNER_PORT) || 17778,
    device: (env.SCANNER_DEVICE || '').trim(),
    source: (env.SCANNER_SOURCE || '').trim(),
    recognizeType: (env.SCANNER_RECOGNIZE_TYPE || 'twid').trim(),
    timeout: Math.min(120, Math.max(5, Number(env.SCANNER_TIMEOUT) || 30)),
    pollInterval: Math.min(10000, Math.max(500, Number(env.SCANNER_POLL_INTERVAL) || 1500)),
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

export class ScannerService {
  /**
   * @param {ReturnType<typeof readScannerConfig>} config
   * @param {object} hooks
   * @param {(status: object) => void} [hooks.onStatus]   狀態變更
   * @param {() => void} [hooks.onScanning]               開始掃描
   * @param {(card: object) => void} [hooks.onResult]     掃描成功 { name, idNumber（遮罩）, docType, scanId }
   * @param {(err: Error) => void} [hooks.onError]        掃描失敗
   * @param {(recognizedata: unknown) => void} [hooks.onPage]  每頁原始辨識資料（僅供 idcard:test 使用，請勿寫入記錄）
   * @param {(data: unknown) => void} [hooks.onRawImageDone]  LIBWFX_NOTIFY_IMAGE_DONE 完整原始資料（僅供 idcard:test 使用，請勿寫入記錄）
   */
  constructor(config, hooks = {}) {
    this.config = config
    this.hooks = hooks
    this.client = null
    this.job = null
    this.setupTimer = null
    this.pollMode = false // 攝影機式裝置：以輪詢掃描偵測證件
    this.pollPaused = false
    this.pollTimer = null
    this.scans = new Map() // scanId → { name, idNumber（完整）, image（base64 JPG）, docType, at }
    this.defaultDocType = DOC_TYPES.includes(config.recognizeType) ? config.recognizeType : DOC_TYPES[0]
    this.docType = this.defaultDocType // 訪客目前選擇的證件類型
    this.baseProps = null // 掃描參數（不含 recognize-type），切換證件類型時重送
    this.appliedType = '' // 掃描服務目前設定的 recognize-type（含額外參數）
    this.state = {
      type: config.type,
      docTypes: DOC_TYPES,
      defaultDocType: this.defaultDocType,
      connected: false,
      ready: config.type === 'mock',
      device: config.type === 'mock' ? '模擬' : '',
      source: '',
      armed: false,
      scanning: false,
      error: '',
      errorCode: '', // 例 OCCUPIED（被其他程式佔用）、NO_DEVICE、OFFLINE，供櫃台畫面顯示原因
    }
  }

  getStatus() {
    return { ...this.state }
  }

  /** 暫存完整掃描資料，回傳給瀏覽器的公開資料 { name, idNumber（遮罩）, docType, scanId } */
  keepScan({ name, idNumber, idNumberFull, image, docType = this.docType }) {
    this.pruneScans()
    const scanId = randomUUID()
    this.scans.set(scanId, { name, idNumber: idNumberFull || '', image: image || '', docType, at: Date.now() })
    while (this.scans.size > SCAN_MAX) this.scans.delete(this.scans.keys().next().value)
    return { name, idNumber, docType, scanId }
  }

  /** 訪客切換證件類型（不合法的值改用預設）；實際切換在下一次掃描前送出（runScan） */
  setDocType(docType) {
    const next = DOC_TYPES.includes(docType) ? docType : this.defaultDocType
    if (next !== this.docType) logger.info('Scanner', `證件類型切換為 ${next}`)
    this.docType = next
  }

  /** 掃描前確認掃描服務的 recognize-type 與這次工作相同，不同時重送 LibWFX_SetProperty */
  async applyDocType(docType) {
    if (!this.baseProps || this.appliedType === docType) return
    const props = { ...this.baseProps, 'recognize-type': docType }
    try {
      await this.client.call('LibWFX_SetProperty', { ...props, ...DOC_TYPE_PROPS[docType] })
    } catch (err) {
      if (!DOC_TYPE_PROPS[docType]) throw err
      // 額外參數不被支援（例如未安裝 Plustek OCR 時的 passport-viz）：只設定 recognize-type
      logger.warning('Scanner', `額外掃描參數設定失敗，改用基本參數：${err.message}`)
      await this.client.call('LibWFX_SetProperty', props)
    }
    this.appliedType = docType
    logger.info('Scanner', `辨識類型：${docType}`)
  }

  /** 取得暫存的完整掃描資料（不清除，報到失敗時可重試）；找不到或已過期回傳 null */
  getScan(scanId) {
    this.pruneScans()
    return (scanId && this.scans.get(String(scanId))) || null
  }

  /** 報到成功後清除 */
  dropScan(scanId) {
    if (scanId) this.scans.delete(String(scanId))
  }

  pruneScans() {
    const limit = Date.now() - SCAN_TTL_MS
    for (const [id, s] of this.scans) if (s.at < limit) this.scans.delete(id)
  }

  setState(patch) {
    const before = JSON.stringify(this.state)
    Object.assign(this.state, patch)
    if (JSON.stringify(this.state) !== before) this.hooks.onStatus?.(this.getStatus())
  }

  start() {
    if (this.config.type === 'mock') {
      logger.info('Scanner', '證件掃描器：模擬模式（SCANNER_TYPE=mock）')
      return this
    }
    const { host, port } = this.config
    const client = new WebFxScanClient({ host, port })
    this.client = client
    let offlineLogged = false

    client.on('open', () => {
      offlineLogged = false
      logger.info('Scanner', `已連線掃描服務 ${client.url}`)
      this.setState({ connected: true, error: '', errorCode: '' })
      this.setup()
    })
    client.on('close', () => {
      if (client.closedByUser) return
      logger.warning('Scanner', '與掃描服務的連線中斷，將自動重新連線')
      this.failJob(new WebFxScanError('與掃描服務的連線中斷', { code: 'OFFLINE' }))
      this.setState({ connected: false, ready: false, error: '連線中斷', errorCode: 'OFFLINE' })
    })
    client.on('error', (err) => {
      if (!this.state.connected && !offlineLogged) {
        offlineLogged = true
        logger.warning('Scanner', `無法連線掃描服務 ${client.url}（請確認已安裝 Plustek SDK 且服務已啟動）：${err.message}`)
        this.setState({ error: '無法連線掃描服務', errorCode: 'OFFLINE' })
      }
    })
    client.on('event', (code) => {
      if (code !== EVENT_PAPER_READY) return
      if (!this.state.armed) return logger.debug('Scanner', '偵測到證件，但目前不在身份驗證步驟，略過')
      if (!this.job && this.state.ready) this.startJob('auto').catch(() => {})
    })
    client.on('imageDone', (data) => this.onImageDone(data))
    client.on('end', () => this.finishJob())
    client.on('exception', (data) => {
      const message = data?.message || data?.notify_code || '裝置異常'
      logger.warning('Scanner', `掃描器異常：${typeof message === 'string' ? message : JSON.stringify(message)}`)
      this.failJob(new WebFxScanError(`掃描器異常：${message}`, { code: 'DEVICE_ERROR' }))
    })

    client.connect()
    return this
  }

  stop() {
    clearTimeout(this.setupTimer)
    clearTimeout(this.pollTimer)
    this.client?.close()
  }

  /** 連線後初始化：Init → 裝置 → 來源 → 設定掃描參數（自動掃描 + 辨識） */
  async setup() {
    clearTimeout(this.setupTimer)
    const { client, config } = this
    try {
      try {
        await client.call('LibWFX_Init', undefined, { okCodes: [0, 1001, 1002, 1003] })
      } catch (err) {
        if (err.errCode === ERR_SERVER_OCCUPIED) {
          throw new WebFxScanError(
            '掃描服務已被其他程式佔用（1014）：請關閉瀏覽器中的 Plustek 範例頁、其他使用掃描器的程式，或另一個執行中的 kiosk 服務',
            { code: 'OCCUPIED', errCode: err.errCode, func: err.func },
          )
        }
        throw err
      }

      const list = await client.call('LibWFX_GetDeviesList')
      const devices = [].concat(list?.szDevicesList || []).filter(Boolean)
      if (!devices.length) throw new WebFxScanError('未偵測到掃描器（請確認掃描器已接上且已安裝驅動程式）', { code: 'NO_DEVICE' })
      const device = config.device || devices[0]
      if (config.device && !devices.includes(config.device)) {
        throw new WebFxScanError(`找不到裝置 ${config.device}（偵測到：${devices.join(', ')}）`, { code: 'NO_DEVICE' })
      }

      let source = config.source
      if (!source) {
        try {
          const cap = await client.call('LibWFX_GetDeviceCapability', { 'device-name': device })
          source = sourcesFromCapability(cap)[0] || ''
        } catch (err) {
          logger.warning('Scanner', `無法取得裝置能力：${err.message}`)
        }
      }
      if (!source) source = fallbackSources(device)[0] || ''
      if (!source) throw new WebFxScanError('無法判斷掃描來源，請於系統設定填寫 SCANNER_SOURCE', { code: 'NO_SOURCE' })

      const pollMode = source === 'Camera'
      // 參數同 SDK 範例頁預設（resolution 300、color）；攝影機式裝置不支援 autoscan 事件，改用輪詢
      this.baseProps = {
        'device-name': device,
        source,
        resolution: 300,
        mode: 'color',
        ...(pollMode ? {} : { autoscan: true }),
        base64enc: true,
      }
      this.appliedType = '' // 新連線：重新設定
      await this.applyDocType(this.docType)
      this.pollMode = pollMode
      logger.info(
        'Scanner',
        `掃描器就緒：${device}（${source}，辨識 ${this.docType}${pollMode ? '，輪詢偵測證件' : ''}）`,
      )
      this.setState({ ready: true, device, source, error: '', errorCode: '' })
      this.schedulePoll(0)
    } catch (err) {
      logger.error('Scanner', `掃描器初始化失敗：${err.message}`)
      this.setState({ ready: false, error: err.message, errorCode: err.code || 'SCANNER_ERROR' })
      // 15 秒後以全新連線重試（例如掃描器稍後才接上、佔用的程式已關閉）。
      // 不在同一連線上重送 LibWFX_Init：服務在回覆錯誤後對同一連線的 Init 不再回應（會逾時）。
      if (client.connected) client.restart(15000)
    }
  }

  /** @param {string} [docType] 訪客選擇的證件類型（未帶則沿用目前設定） */
  arm(docType) {
    if (docType !== undefined) this.setDocType(docType)
    if (!this.state.armed) logger.debug('Scanner', '等待證件插入（自動掃描）')
    this.pollPaused = false
    this.setState({ armed: true })
    this.schedulePoll(0)
  }

  disarm() {
    clearTimeout(this.pollTimer)
    this.setState({ armed: false })
  }

  /** 攝影機式裝置：等待中時定時送出掃描（未放證件時服務回覆 16，靜默略過） */
  schedulePoll(delay = this.config.pollInterval) {
    clearTimeout(this.pollTimer)
    if (!this.pollMode || !this.state.armed || this.pollPaused) return
    this.pollTimer = setTimeout(() => {
      if (!this.state.ready || !this.state.armed || this.pollPaused) return
      if (this.job) return this.schedulePoll()
      this.startJob('auto', { probe: true }).catch(() => {})
    }, delay)
  }

  /**
   * 手動掃描（重試按鈕）；掃描進行中時等待同一次結果
   * @param {string} [docType] 訪客選擇的證件類型（未帶則沿用目前設定）
   */
  async scanNow(docType) {
    if (docType !== undefined) this.setDocType(docType)
    if (this.config.type === 'mock') {
      this.hooks.onScanning?.()
      await sleep(1500)
      const card = this.keepScan(
        this.docType === 'passport'
          ? { name: 'WANG XIAO MING', idNumber: '3123****89', idNumberFull: '312345689', image: '' }
          : { name: '王小明', idNumber: 'A123****89', idNumberFull: 'A123456789', image: '' },
      )
      this.hooks.onResult?.(card)
      return card
    }
    // 進行中的是切換前證件類型的掃描：等它結束（finishJob 會靜默捨棄）再以新類型掃描
    while (this.job && this.job.docType !== this.docType) await this.job.promise.catch(() => {})
    if (this.job) {
      // 輪詢中的探測掃描轉為手動：結果（含「未放入證件」）都要回報
      if (this.job.probe) {
        this.job.probe = false
        this.announceJob(this.job)
      }
      return this.job.promise
    }
    if (!this.state.connected) {
      throw new WebFxScanError('掃描服務未連線', { code: 'OFFLINE' })
    }
    if (!this.state.ready) {
      throw new WebFxScanError(this.state.error || '掃描器尚未就緒', { code: 'OFFLINE' })
    }
    return this.startJob('manual')
  }

  /**
   * @param {'auto'|'manual'} origin
   * @param {{ probe?: boolean }} opts probe：輪詢探測，服務確認開始掃描（有證件）後才通知畫面
   */
  startJob(origin, { probe = false } = {}) {
    let resolve, reject
    const promise = new Promise((res, rej) => {
      resolve = res
      reject = rej
    })
    const job = {
      origin,
      probe,
      docType: this.docType,
      announced: false,
      attempt: 1,
      pages: [],
      resolve,
      reject,
      promise,
      timer: null,
    }
    this.job = job
    this.resetJobTimer()
    if (!probe) this.announceJob(job)
    this.runScan(job)
    return promise
  }

  /** 送出一次掃描（首次與辨識不完整時的自動重掃共用） */
  async runScan(job) {
    try {
      try {
        await this.applyDocType(job.docType) // 證件類型與上次不同時先切換
      } catch (err) {
        throw new WebFxScanError(`無法切換證件類型（${job.docType}）：${err.message}`, {
          code: 'SCANNER_ERROR',
          errCode: err.errCode,
        })
      }
      if (this.job !== job) return
      await this.client.call('LibWFX_AsynchronizeScan', undefined, { timeoutMs: this.config.timeout * 1000 })
      if (this.job === job) this.announceJob(job)
    } catch (err) {
      if (this.job !== job) return
      if (err.errCode === ERR_PAPER_NOT_READY) {
        if (job.probe && !job.announced) {
          // 尚未放入證件：靜默結束，稍後再試（自動重掃時證件被拿走則走下方的失敗提示）
          this.endJob()
          job.reject(err)
          return this.schedulePoll()
        }
        return this.failJob(
          new WebFxScanError('未偵測到證件，請將證件放入掃描器', { code: 'NOT_READY', errCode: err.errCode }),
        )
      }
      this.failJob(err)
    }
  }

  /**
   * 辨識結果是否可用
   *   twid / insurance（健保卡）：要有姓名，且身分證 / 居留證號格式與檢查碼正確（攝影機式裝置在證件移動、反光時常讀錯字，以檢查碼把關）
   *   passport：姓名與護照號碼都要有（後端 passport_number 必填）；MRZ 本身由辨識引擎檢查
   *   其他：姓名或證號其一
   */
  isAcceptable(card, docType = this.docType) {
    if (!card) return false
    if (docType === 'twid' || docType === 'insurance') return !!card.name && card.idValid
    if (docType === 'passport') return !!(card.name && card.idNumber)
    return !!(card.name || card.idNumber)
  }

  /** 通知畫面開始掃描（每個工作只通知一次） */
  announceJob(job) {
    if (job.announced) return
    job.announced = true
    this.setState({ scanning: true })
    this.hooks.onScanning?.()
    logger.info('Scanner', `開始掃描證件（${job.origin === 'auto' ? '自動' : '手動'}）`)
  }

  resetJobTimer() {
    const job = this.job
    if (!job) return
    clearTimeout(job.timer)
    job.timer = setTimeout(
      () => this.failJob(new WebFxScanError(`掃描逾時（${this.config.timeout} 秒）`, { code: 'TIMEOUT' })),
      this.config.timeout * 1000,
    )
  }

  onImageDone(data) {
    this.hooks.onRawImageDone?.(data)
    if (!this.job) return
    if (data?.err_code) {
      return this.failJob(new WebFxScanError(`掃描失敗（${data.err_code}）`, { code: 'SCAN_FAILED', errCode: data.err_code }))
    }
    const recognizedata = data?.message?.recognizedata
    const image = typeof data?.message?.base64 === 'string' ? data.message.base64.replace(/\s+/g, '') : ''
    this.job.pages.push({ recognizedata, image })
    this.hooks.onPage?.(recognizedata)
    this.resetJobTimer()
  }

  finishJob() {
    const job = this.job
    if (!job) return
    const { docType } = job
    if (docType !== this.docType) {
      // 掃描期間訪客切換了證件類型：捨棄這次結果，立即以新類型重新偵測
      logger.info('Scanner', `證件類型已切換（${docType} → ${this.docType}），捨棄本次掃描`)
      this.endJob()
      job.reject(new WebFxScanError('證件類型已切換', { code: 'DOC_TYPE_CHANGED' }))
      return this.schedulePoll(0)
    }
    let card = null
    let image = ''
    for (const page of job.pages) {
      try {
        const c = normalizeIdCard(page.recognizedata, docType)
        if (!card || this.isAcceptable(c, docType)) {
          card = c
          image = page.image
        }
        if (this.isAcceptable(c, docType)) break
      } catch {
        /* 下一頁（例如背面） */
      }
    }
    if (!this.isAcceptable(card, docType)) {
      // 辨識不完整或讀錯（例如證件還在移動）：證件應仍在掃描器上，稍候自動重掃
      const idState = !card?.idNumber ? '無' : card.idValid || docType === 'passport' ? '有' : '檢查碼錯誤'
      const detail = card
        ? `姓名${card.name ? '有' : '無'}、證號${idState}`
        : `無資料，欄位：${job.pages.flatMap((p) => describeKeys(p.recognizedata)).join(', ') || '無'}`
      if (job.attempt < SCAN_ATTEMPTS) {
        logger.warning('Scanner', `辨識結果不完整（${detail}），第 ${job.attempt + 1} 次重新掃描`)
        job.attempt += 1
        job.pages = []
        this.resetJobTimer()
        setTimeout(() => {
          if (this.job === job) this.runScan(job)
        }, RETRY_DELAY_MS)
        return
      }
      logger.warning('Scanner', `無法辨識證件資料（已掃描 ${job.attempt} 次，${detail}）`)
      return this.failJob(new WebFxScanError('無法辨識證件資料，請將證件平放對齊後重試', { code: 'NO_DATA' }))
    }
    this.endJob()
    this.pollPaused = true // 證件可能仍在掃描器上，避免重複辨識；下次 arm() 再恢復輪詢
    if (!image) image = job.pages.find((p) => p.image)?.image || ''
    logger.info(
      'Scanner',
      `證件辨識完成：${card.name || '（無姓名）'}／${card.idNumber || '（無證號）'}（${image ? '含證件影像' : '無證件影像'}）`,
    )
    const pub = this.keepScan({ ...card, image, docType })
    job.resolve(pub)
    this.hooks.onResult?.(pub)
  }

  failJob(err) {
    const job = this.job
    if (!job) return
    this.endJob()
    if (job.probe && !job.announced) {
      // 輪詢探測在服務確認開始掃描前就失敗（例如逾時）：只記錄，不打擾訪客畫面，稍後重試
      logger.warning('Scanner', `偵測證件失敗：${err.message}`)
      job.reject(err)
      return this.schedulePoll(this.config.pollInterval * 4)
    }
    this.pollPaused = true // 失敗後等訪客按重試（scanNow）或重新進入身份驗證頁
    logger.warning('Scanner', `證件掃描失敗：${err.message}`)
    job.reject(err)
    this.hooks.onError?.(err)
  }

  endJob() {
    clearTimeout(this.job?.timer)
    this.job = null
    this.setState({ scanning: false })
  }
}

// ── 服務單例（server/index.js 使用） ──
let service = null

/** 啟動掃描器服務（依 .env 設定） */
export function startScanner(hooks) {
  service = new ScannerService(readScannerConfig(), hooks).start()
  return service
}

export const getScanner = () => service
