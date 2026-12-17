// 離線資料：連不到後端時，訪客機仍可「有預約報到」與「無預約登記並直接報到」
//
// 連線時（每 REFRESH_MS 一次、服務啟動時、連線恢復並補送暫存資料後）從後端下載：
//   GET /guest/data          當日、已通知的預約單（含速通碼）
//   GET /guest/slot          證件櫃與目前狀態
//   GET /data_setting/index  樓層 / 公司 / 拜訪事由（無預約登記用）
//   GET /guest/card          離線用的樓層門禁卡（每層一張、已預先設定權限；訪客卡編號 person_id = 前綴 + 樓層，
//                            例 VTOR15，前綴為 FACTORY_SPECIAL_CARD_PREFIX，預設 VTOR；
//                            設定為空白時 person_id 直接是樓層（例 15），改為逐層以樓層查詢並只留 person_id 完全相符的卡）
// 存在 data/offline-cache.json（更新 dist/ 不會刪除）。
//
// 離線時由這裡代替後端回應（server/factoryApi.js 呼叫 handle()），畫面不需區分線上 / 離線：
//   GET  /guest/applies      以速通碼查本機的當日預約單
//   GET  /guest/slot         本機的證件櫃（扣掉離線期間已使用的）
//   GET  /data_setting/index 本機的樓層 / 公司 / 拜訪事由
//   POST /guest/create       產生離線單號（訪客機代號 + 日期 + 流水號），暫存 POST /guest/create/offline，
//                            回傳預約資料讓訪客直接進入報到流程（狀態 20 已通知）
//   POST /guest/done         配發受訪公司所在樓層的離線卡，暫存 POST /guest/done/offline，回傳卡號供列印訪客證
//   POST /guest/leave        離場一律由後台手動處理：離線時、或感應離線期間發出的樓層卡（連線後也一樣），
//                            都不受理並提示洽櫃台（樓層卡多人共用，後端也無法以卡號辨識訪客）
// 暫存的請求由 offlineQueue 依序補送，所以「新增」一定排在同一張單的「進場」之前。
//
// 本機狀態（data/offline-local.json）：離線單號流水號、離線報到過的預約單、離線期間占用的證件櫃。
// 跨日清除單號流水號與已報到；占用的證件櫃保留到後端資料顯示為使用中（離線報到已同步）為止，避免重複使用。
import fs from 'node:fs'
import path from 'node:path'
import { logger } from './logger.js'
import { DATA_DIR, OFFLINE_CACHE_FILE, OFFLINE_LOCAL_FILE } from './paths.js'

const REFRESH_MS = 5 * 60_000
/** 後端分頁時最多抓幾頁（避免後端忽略 page 參數時無限迴圈） */
const MAX_PAGES = 50
/** 離線單號狀態：已通知（後端範例即為 20），建單後直接報到 */
const OFFLINE_CREATE_STATUS = 20

// ── 時間格式（本機時區） ──
const pad = (n, len = 2) => String(n).padStart(len, '0')
const dateOf = (d = new Date()) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const timeOf = (d = new Date()) => `${pad(d.getHours())}:${pad(d.getMinutes())}`
const dateTimeOf = (d = new Date()) => `${dateOf(d)} ${timeOf(d)}:${pad(d.getSeconds())}`

function readJson(file, fallback) {
  try {
    const data = JSON.parse(fs.readFileSync(file, 'utf8'))
    return data && typeof data === 'object' && !Array.isArray(data) ? data : fallback
  } catch (err) {
    if (err.code !== 'ENOENT') logger.error('OfflineData', `讀取 ${path.basename(file)} 失敗：${err.message}`)
    return fallback
  }
}

/** 先寫暫存檔再改名，避免寫到一半斷電造成檔案損毀 */
function writeJson(file, data) {
  fs.mkdirSync(DATA_DIR, { recursive: true })
  const tmp = `${file}.tmp`
  fs.writeFileSync(tmp, JSON.stringify(data, null, 2), 'utf8')
  fs.renameSync(tmp, file)
}

/** 列表 API 的 data 為 { items, total, ... } 或陣列 */
const listOf = (data) => (Array.isArray(data) ? data : Array.isArray(data?.items) ? data.items : [])

const ok = (data, status = 200) => ({ status, body: { status: true, error_code: 0, data } })
const fail = (status, message) => ({ status, body: { status: false, error_code: status, error_message: message } })

const emptyLocal = (date) => ({ date, seq: 0, created: [], checkedIn: {}, slots: {} })

/**
 * 樓層統一格式以便比對：去掉空白 / 連字號 / 底線與結尾的 F，數字去掉前導 0，負數改為 B
 * 例 '15F'、'15'、'015' → '15'；'-1'、'B1F' → 'B1'
 */
function normFloor(v) {
  const raw = String(v ?? '').trim().toUpperCase()
  if (/^-\s*\d+$/.test(raw)) return `B${Number(raw.replace(/\D/g, ''))}`
  const s = raw.replace(/[\s_-]/g, '').replace(/F$/, '')
  return /^\d+$/.test(s) ? String(Number(s)) : s
}

/**
 * @param {object} opts
 * @param {(method: string, path: string, opts?: { query?: object, body?: any }) => Promise<{ status: number, data: any }>} opts.send  呼叫後端（callFactory）
 * @param {{ enqueue: (method: string, path: string, body: any, reason?: string) => { id: string } }} opts.queue  離線暫存佇列
 * @param {() => boolean} opts.isOnline
 */
export function createOfflineData({ send, queue, isOnline }) {
  // cache：後端下載的資料 { date, appliesAt, applies, slotsAt, slots, optionsAt, options }
  let cache = readJson(OFFLINE_CACHE_FILE, {})
  let local = readJson(OFFLINE_LOCAL_FILE, emptyLocal(dateOf()))
  let timer = null
  let refreshing = null
  let lastError = ''
  const listeners = new Set()

  const saveCache = () => writeJson(OFFLINE_CACHE_FILE, cache)
  const saveLocal = () => writeJson(OFFLINE_LOCAL_FILE, local)
  const notify = () => {
    const status = getStatus()
    for (const fn of listeners) fn(status)
  }

  /** 跨日：前一天的離線狀態不再適用（單號流水號、已報到）；占用的證件櫃保留，直到後端資料顯示為使用中 */
  function ensureToday() {
    const today = dateOf()
    if (local.date === today) return
    const slots = local.slots || {}
    local = emptyLocal(today)
    local.slots = slots
    saveLocal()
  }

  /** 樓層卡前綴：沒有這個設定時預設 VTOR；設定為空白 = 不用前綴，person_id 直接是樓層 */
  const cardPrefix = () => {
    const v = process.env.FACTORY_SPECIAL_CARD_PREFIX
    return v === undefined ? 'VTOR' : String(v).trim()
  }

  /** 樓層卡的樓層：person_id 去掉前綴（例 VTOR15 → 15；無前綴時 15 → 15） */
  function cardFloor(card) {
    const pid = String(card?.person_id ?? '').trim()
    const prefix = String(cache.cardPrefix ?? cardPrefix()).toUpperCase()
    if (!prefix) return normFloor(pid)
    const i = pid.toUpperCase().indexOf(prefix)
    return normFloor(i >= 0 ? pid.slice(i + prefix.length) : pid)
  }

  /** 樓層的離線卡 */
  const cardForFloor = (floor) =>
    floor === null || floor === undefined || floor === ''
      ? null
      : (cache.cards || []).find((c) => c.card_number && cardFloor(c) === normFloor(floor)) || null

  /** 是否為樓層卡（多人共用，無法以卡號辨識訪客，離場由後台手動處理） */
  const isFloorCard = (code) => (cache.cards || []).some((c) => String(c.card_number) === code)

  /** 門牌所在樓層（樓層 / 公司資料） */
  function doorplateFloor(doorplateId) {
    for (const f of listOf(cache.options)) {
      if ((f.companies || []).some((c) => String(c.id) === String(doorplateId))) return String(f.floor ?? '')
    }
    return null
  }

  /** 以受訪公司名稱查樓層（後端 /guest/data 沒有 floor、doorplate_id 時的備援）；同名公司在不同樓層時無法判斷 */
  function companyFloor(name) {
    const key = String(name ?? '').trim()
    if (!key) return null
    const floors = new Set(
      listOf(cache.options)
        .filter((f) => (f.companies || []).some((c) => String(c.company_name ?? '').trim() === key))
        .map((f) => String(f.floor ?? '')),
    )
    return floors.size === 1 ? [...floors][0] : null
  }

  /** 預約單的受訪樓層：後端 /guest/data 有 floor 時優先，否則以門牌查詢，再不行以受訪公司名稱查詢 */
  const applyFloor = (apply) =>
    apply.floor !== null && apply.floor !== undefined && apply.floor !== ''
      ? String(apply.floor)
      : doorplateFloor(apply.doorplate_id) || companyFloor(apply.host_company_name)

  /** 有樓層 / 公司資料但沒有離線卡的樓層（離線時無法報到） */
  function floorsWithoutCard() {
    if (!cache.cards) return []
    return listOf(cache.options)
      .filter((f) => (f.companies || []).length && !cardForFloor(f.floor))
      .map((f) => String(f.floor))
  }

  function getStatus() {
    const today = dateOf()
    return {
      date: cache.date || null,
      appliesAt: cache.appliesAt || null,
      applies: cache.date === today ? (cache.applies || []).length : 0,
      slotsAt: cache.slotsAt || null,
      optionsAt: cache.optionsAt || null,
      cardsAt: cache.cardsAt || null,
      cardPrefix: cache.cardPrefix ?? null, // '' = 未設定前綴，以樓層為編號
      cards: (cache.cards || []).length,
      floorsWithoutCard: floorsWithoutCard(),
      offlineCreated: local.date === today ? local.created.length : 0,
      offlineCheckedIn: local.date === today ? Object.keys(local.checkedIn).length : 0,
      lastError,
      // 櫃台「離線資料」視窗的明細
      cardList: (cache.cards || []).map((c) => ({ floor: cardFloor(c), card_number: c.card_number, person_id: c.person_id })),
      checkIns:
        local.date === today
          ? Object.entries(local.checkedIn).map(([reservationId, c]) => ({
              reservation_id: reservationId,
              walk_in: local.created.some((a) => a.reservation_id === reservationId),
              ...c,
            }))
          : [],
      walkInsPending: local.date === today ? local.created.filter((a) => !local.checkedIn[a.reservation_id]).map((a) => a.reservation_id) : [],
    }
  }

  // ── 下載 ──────────────────────────────────────────

  async function getOk(p, query) {
    const r = await send('GET', p, { query })
    if (r.status < 200 || r.status >= 300 || r.data?.status === false) {
      throw new Error(`${p}：${r.data?.error_message || `HTTP ${r.status}`}`)
    }
    return r.data?.data
  }

  /**
   * 下載分頁列表：依 total 逐頁抓到齊；後端忽略分頁參數時以「這頁沒有新資料」停止
   * @param {string} label  記錄用名稱
   * @param {(item: any) => string|null} keyOf  去重用的鍵，回傳 null 表示略過
   */
  async function downloadList(label, p, query, keyOf) {
    const byKey = new Map()
    let total = 0
    for (let page = 1; page <= MAX_PAGES; page++) {
      const data = await getOk(p, { ...query, per_page: -1, page })
      const items = listOf(data)
      total = Number(data?.total) || items.length
      const before = byKey.size
      for (const item of items) {
        const key = keyOf(item)
        if (key) byKey.set(key, item)
      }
      if (byKey.size >= total || byKey.size === before || !items.length) break
    }
    if (byKey.size < total) {
      logger.warning('OfflineData', `${label}只下載到 ${byKey.size} / ${total} 筆（後端 ${p} 未依 per_page / page 回傳全部資料）`)
    }
    return [...byKey.values()]
  }

  /** 當日預約單 */
  const downloadApplies = () =>
    downloadList('當日預約單', '/guest/data', {}, (a) => (a?.reservation_id ? String(a.id ?? a.reservation_id) : null))

  /** 特殊門禁卡（離線報到配發用）；name 為後端以 person_id 模糊比對的字串 */
  const downloadCards = (name) =>
    downloadList(`特殊門禁卡（${name}）`, '/guest/card', { name }, (c) => (c?.card_number ? String(c.card_number) : null))

  /**
   * 未設定前綴：person_id 直接是樓層（例 15、15F）。後端 guest/card 只能模糊比對，
   * 所以逐層以樓層查詢，只留下 person_id 正好是該樓層的卡（避免撈到 person_id 含有該數字的其他卡）
   */
  async function downloadCardsByFloor(floors) {
    const byCard = new Map()
    for (const floor of floors) {
      const want = normFloor(floor)
      if (!want) continue
      for (const c of await downloadCards(String(floor))) {
        if (normFloor(c.person_id) === want) byCard.set(String(c.card_number), c)
      }
    }
    return [...byCard.values()]
  }

  /** 從後端下載離線所需的資料；各項分開，一項失敗不影響其他項 */
  async function refreshNow() {
    const today = dateOf()
    const errors = []
    const optionsTask = getOk('/data_setting/index').then((data) => {
      cache.options = data
      cache.optionsAt = new Date().toISOString()
    })
    const tasks = [
      downloadApplies().then((applies) => {
        cache.date = today
        cache.applies = applies
        cache.appliesAt = new Date().toISOString()
      }),
      getOk('/guest/slot', { per_page: -1 }).then((data) => {
        cache.slots = listOf(data)
        cache.slotsAt = new Date().toISOString()
      }),
      optionsTask,
      (async () => {
        const prefix = cardPrefix()
        let cards
        if (prefix) {
          cards = await downloadCards(prefix)
        } else {
          // 未設定前綴：依樓層查詢，需要樓層清單（本次下載失敗時用上次的）
          await optionsTask.catch(() => {})
          const floors = [...new Set(listOf(cache.options).map((f) => String(f.floor ?? '')).filter(Boolean))]
          if (!floors.length) throw new Error('未設定離線特殊卡前綴，且沒有樓層資料，無法查詢樓層卡')
          cards = await downloadCardsByFloor(floors)
        }
        cache.cards = cards.map((c) => ({ id: c.id, card_number: String(c.card_number), person_id: c.person_id ?? null }))
        cache.cardPrefix = prefix
        cache.cardsAt = new Date().toISOString()
        if (!cards.length) {
          logger.warning('OfflineData', `查無${prefix ? `前綴「${prefix}」` : '以樓層為編號'}的離線樓層卡，離線時將無法報到`)
        }
      })(),
    ]
    const results = await Promise.allSettled(tasks)
    for (const r of results) if (r.status === 'rejected') errors.push(r.reason?.message || String(r.reason))
    saveCache()
    pruneSlots()
    lastError = errors.join('；')
    if (errors.length) logger.warning('OfflineData', `下載離線資料部分失敗：${lastError}`)
    else {
      logger.info(
        'OfflineData',
        `已下載離線資料：當日預約單 ${cache.applies.length} 筆、證件櫃 ${cache.slots.length} 格、離線樓層卡 ${cache.cards.length} 張`,
      )
    }
    const missing = floorsWithoutCard()
    if (missing.length) logger.warning('OfflineData', `以下樓層沒有離線樓層卡，離線時無法報到：${missing.join('、')}`)
    notify()
  }

  /** 下載離線資料（同一時間只有一輪；離線時不下載） */
  function refresh() {
    if (refreshing) return refreshing
    if (!isOnline()) return Promise.resolve(getStatus())
    refreshing = refreshNow()
      .catch((err) => logger.error('OfflineData', `下載離線資料失敗：${err.message}`))
      .finally(() => {
        refreshing = null
      })
      .then(getStatus)
    return refreshing
  }

  /** 後端已顯示為使用中的證件櫃，不必再由本機標記 */
  function pruneSlots() {
    ensureToday()
    let changed = false
    for (const s of cache.slots || []) {
      if (Number(s.status) === 1 && local.slots[s.id]) {
        delete local.slots[s.id]
        changed = true
      }
    }
    if (changed) saveLocal()
  }

  /** 線上時順便更新快取（畫面查詢證件櫃、選項成功時） */
  function remember(method, p, data) {
    if (method !== 'GET' || data?.status === false) return
    if (p === '/guest/slot') {
      cache.slots = listOf(data?.data)
      cache.slotsAt = new Date().toISOString()
      saveCache()
      pruneSlots()
    } else if (p === '/data_setting/index') {
      cache.options = data?.data
      cache.optionsAt = new Date().toISOString()
      saveCache()
    }
  }

  // ── 本機資料查詢 ────────────────────────────────────

  /** 今天可報到的預約單：下載的（限今天）＋離線新增的，扣掉離線已報到的 */
  function todayApplies() {
    ensureToday()
    const downloaded = cache.date === local.date ? cache.applies || [] : []
    return [...downloaded, ...local.created].filter((a) => !local.checkedIn[a.reservation_id])
  }

  function companyName(doorplateId) {
    for (const f of listOf(cache.options)) {
      const c = (f.companies || []).find((x) => String(x.id) === String(doorplateId))
      if (c) return c.company_name || null
    }
    return null
  }

  /** 證件櫃狀態：後端狀態＋離線期間本機占用 */
  function slotsWithLocal() {
    ensureToday()
    return (cache.slots || []).map((s) => (local.slots[s.id] ? { ...s, status: 1 } : s))
  }

  const kioskCode = () =>
    String(process.env.FACTORY_KIOSK_CODE || '')
      .trim()
      .toUpperCase()

  /** 離線單號：訪客機代號（2 碼英文）+ 年月日 + 當日 4 位流水號，例 GB202612150001 */
  function nextReservationId(code) {
    const prefix = `${code}${dateOf().replace(/-/g, '')}`
    const used = new Set([...(cache.applies || []), ...local.created].map((a) => a.reservation_id))
    let id
    do {
      local.seq += 1
      id = `${prefix}${pad(local.seq, 4)}`
    } while (used.has(id))
    return id
  }

  // ── 離線處理 ──────────────────────────────────────

  function findApplies(query) {
    const code = String(query?.fast_pass_code || '').trim()
    if (!code) return fail(422, '請輸入速通碼')
    const apply = todayApplies().find((a) => a.fast_pass_code && String(a.fast_pass_code) === code)
    if (!apply) return fail(404, '查無今日的預約資料')
    return ok(apply)
  }

  function listSlots() {
    if (!cache.slots) return fail(503, '尚未下載證件櫃資料，離線時無法選擇證件櫃')
    const items = slotsWithLocal()
    return ok({ items, total: items.length, per_page: -1, current_page: 1 })
  }

  function getOptions() {
    if (!cache.options) return fail(503, '尚未下載樓層與公司資料，離線時無法登記')
    return ok(cache.options)
  }

  function create(body) {
    const code = kioskCode()
    if (!/^[A-Z]{2}$/.test(code)) {
      logger.error('OfflineData', '尚未設定離線單號代號（FACTORY_KIOSK_CODE，2 碼英文），離線時無法受理無預約登記')
      return fail(503, '訪客機尚未設定離線單號代號，請洽櫃台人員')
    }
    const visitors = Array.isArray(body?.visitor) ? body.visitor : []
    if (!body?.doorplate_id || !visitors.length) return fail(422, '登記資料不完整')

    ensureToday()
    const now = new Date()
    const end = new Date(now.getTime() + 60 * 60_000)
    const item = {
      reservation_id: nextReservationId(code),
      fast_pass_code: '',
      visit_date: dateOf(now),
      visit_start_time: timeOf(now),
      visit_end_time: dateOf(end) === dateOf(now) ? timeOf(end) : '23:59',
      doorplate_id: Number(body.doorplate_id),
      visit_reason: Number(body.visit_reason),
      reservation_status: OFFLINE_CREATE_STATUS,
      visitor: visitors.map((v) => ({ name: v.name, company_name: v.company_name, phone: v.phone, email: v.email })),
    }
    const job = queue.enqueue('POST', '/guest/create/offline', { data: [item] }, '離線新增')

    // 與 /guest/data、/guest/applies 相同的格式，供接著報到使用
    const apply = {
      id: null,
      reservation_id: item.reservation_id,
      host_name: '',
      host_company_name: companyName(item.doorplate_id),
      doorplate_id: item.doorplate_id,
      floor: doorplateFloor(item.doorplate_id),
      guest_count: visitors.length,
      fast_pass_code: '',
      visitor: visitors.map((v) => ({
        id: null,
        guest_name: v.name,
        guest_company_name: v.company_name || null,
        guest_phone: v.phone,
      })),
      offline: true,
    }
    local.created.push(apply)
    saveLocal()
    logger.warning('OfflineData', `離線新增無預約登記 ${item.reservation_id}，待連線後同步`, { queue_id: job.id })
    notify()
    return ok({ ...apply, queued: true, queue_id: job.id }, 201)
  }

  function done(body) {
    ensureToday()
    const all = [...(cache.date === local.date ? cache.applies || [] : []), ...local.created]
    const apply = all.find(
      (a) =>
        (body?.reservation_id && a.reservation_id === body.reservation_id) ||
        (body?.id !== null && body?.id !== undefined && a.id !== null && String(a.id) === String(body.id)),
    )
    if (!apply) return fail(404, '查無今日的預約資料')
    if (local.checkedIn[apply.reservation_id]) return fail(404, '此預約已完成報到')

    const slot = slotsWithLocal().find((s) => String(s.id) === String(body?.slot))
    if (!slot) return fail(404, '查無此證件櫃')
    if (Number(slot.status) !== 0) return fail(404, '證件櫃使用中，請重新選擇')

    // 配發受訪公司所在樓層的離線卡（每層一張、多人共用，已預先設定權限）
    const floor = applyFloor(apply)
    const card = cardForFloor(floor)
    if (!card) {
      logger.error(
        'OfflineData',
        floor
          ? `${apply.reservation_id}：受訪樓層「${floor}」沒有離線樓層卡（${(cache.cardPrefix ?? cardPrefix()) ? `前綴 ${cache.cardPrefix ?? cardPrefix()}` : '未設定前綴，以樓層為編號'}）`
          : `${apply.reservation_id}：無法判斷受訪樓層（後端 guest/data 未回傳 floor / doorplate_id，受訪公司「${apply.host_company_name ?? ''}」在樓層與公司資料中找不到或不只一層）`,
        { floor: apply.floor, doorplate_id: apply.doorplate_id, host_company_name: apply.host_company_name },
      )
      return fail(404, '目前無可使用的門禁卡，請洽櫃台人員')
    }
    const cardNo = String(card.card_number)
    // 證件姓名：人臉辨識路徑沒有證件，以第一位訪客姓名代替（後端欄位必填）
    const guestName = String(body?.guest_name || apply.visitor?.[0]?.guest_name || '').trim()
    const item = {
      reservation_id: apply.reservation_id,
      card_number: cardNo,
      slot: Number(slot.id),
      guest_name: guestName,
      consent_form: Number(body?.consent_form) ? 1 : 0,
      check_in_at: dateTimeOf(),
    }
    const job = queue.enqueue('POST', '/guest/done/offline', { data: [item] }, '離線進場')

    local.checkedIn[apply.reservation_id] = {
      card_number: cardNo,
      slot: slot.id,
      slot_name: slot.name,
      floor,
      company: apply.host_company_name || companyName(apply.doorplate_id) || '',
      guest_name: guestName,
      guest_count: apply.guest_count,
      at: item.check_in_at,
    }
    local.slots[slot.id] = apply.reservation_id
    saveLocal()
    logger.warning('OfflineData', `離線報到 ${apply.reservation_id}：證件櫃 ${slot.name}、${floor} 樓離線卡 ${cardNo}，待連線後同步`, {
      queue_id: job.id,
    })
    notify()
    return ok(
      {
        id: apply.id,
        reservation_id: apply.reservation_id,
        guest_count: apply.guest_count,
        access_card_no: cardNo,
        offline: true,
      },
      201,
    )
  }

  /**
   * 離場（POST /guest/leave）：離線期間與離線發出的樓層卡，一律由後台手動辦理離場
   *   - 樓層卡（多人共用，無法辨識是哪位訪客；連線時也一樣）
   *   - 網路中斷時的任何離場（不暫存，避免連線後補送的離場與後台手動處理重複或卡住佇列）
   */
  function leave(body) {
    const code = String(body?.card_no || '').trim()
    if (isFloorCard(code)) {
      logger.info('OfflineData', `感應離線樓層卡 ${code} 辦離場，提示洽櫃台由後台處理`)
      // 不用 404：畫面會顯示「查無訪客紀錄」標題
      return fail(503, '此訪客證為網路中斷期間發出，請洽櫃台人員辦理離場')
    }
    return fail(503, '網路中斷期間無法辦理離場，請洽櫃台人員協助')
  }

  /**
   * 不論目前是否連線，都只能在本機處理的請求：
   *   - 離線新增的預約辦報到：後端要等補送並由排程寫入後才有這張單（期間連線恢復也一樣）
   *   - 感應離線樓層卡辦離場：提示洽櫃台（不送後端）
   */
  function mustHandleLocally(method, p, body) {
    if (method !== 'POST') return false
    if (p === '/guest/done') {
      ensureToday()
      return !!body?.reservation_id && local.created.some((a) => a.reservation_id === body.reservation_id)
    }
    if (p === '/guest/leave') return isFloorCard(String(body?.card_no || '').trim())
    return false
  }

  /**
   * 離線時代替後端回應
   * @returns {{ status: number, body: object } | null}  null = 不處理（交給原本的流程：離線暫存或回傳錯誤）
   */
  function handle(method, p, { query, body } = {}) {
    const key = `${method} ${p}`
    try {
      switch (key) {
        case 'GET /guest/applies':
          return findApplies(query)
        case 'GET /guest/slot':
          return listSlots()
        case 'GET /data_setting/index':
          return getOptions()
        case 'POST /guest/create':
          return create(body)
        case 'POST /guest/done':
          return done(body)
        case 'POST /guest/leave':
          return leave(body)
        default:
          return null
      }
    } catch (err) {
      logger.error('OfflineData', `離線處理 ${key} 失敗：${err.message}`)
      return fail(500, '離線處理失敗，請洽櫃台人員')
    }
  }

  return {
    handle,
    mustHandleLocally,
    remember,
    refresh,
    getStatus,

    /** 訂閱狀態變更，回傳取消訂閱的函式 */
    onChange(fn) {
      listeners.add(fn)
      return () => listeners.delete(fn)
    },

    start() {
      ensureToday()
      timer = setInterval(() => refresh(), REFRESH_MS)
      refresh()
      return this
    },
    stop() {
      clearInterval(timer)
    },
  }
}
