// 證件辨識結果（WebFXScan recognizedata）轉換為訪客資料 { name, idNumber（遮罩）, idNumberFull }
//
// SDK 文件未列出 twid（台灣身分證）辨識結果的欄位名稱，此處以寬鬆規則比對：
//   姓名：欄位名稱含 name / 姓名（優先取含中文的值）
//   證號：欄位名稱含 idno / idnumber / 身分證，或任何符合台灣身分證格式（A123456789）的值
// A62 實測（twid 正面，Type: 'TWID-F'）的欄位為 Name、ID；生日、發證日期辨識不穩定，不採用。
// 健保卡（insurance）沿用同一套規則（欄位名稱待實測確認）；護照（passport）另見 normalizePassport。
// 現場可用 npm run idcard:test 查看實際欄位，必要時調整下方候選規則。
// ※ idNumberFull 只留在本機服務（index.js 暫存，報到時送後端），不可送到瀏覽器或寫入記錄。

const TW_ID_RE = /^[A-Z][12A-D89]\d{8}$/ // 含新式居留證（第二碼 A-D / 8 / 9）
const NAME_KEY_RE = /name$|姓名/i
// 排除：英文名、檔名 / 裝置名，以及身分證背面的父母 / 配偶姓名、出生地等
const NAME_EXCLUDE_RE =
  /eng|english|en_?name|first|last|sur|given|file|device|image|father|mother|spouse|mate|parent|company|place|父|母|配偶/i
const ID_KEY_RE =
  /^(id|identity_?(no|number)|personal_?id|document_?(no|number)|doc_?no)$|id_?(no|num(ber)?)$|id_?card(_?no)?$|身分證|統一證號/i
const HAS_CJK = /[㐀-鿿]/

/** 將巢狀物件攤平成 [鍵路徑, 字串值] */
function flatten(value, prefix = '', out = []) {
  if (value === null || value === undefined) return out
  if (typeof value === 'string' || typeof value === 'number') {
    out.push([prefix, String(value).trim()])
  } else if (Array.isArray(value)) {
    value.forEach((v, i) => flatten(v, `${prefix}[${i}]`, out))
  } else if (typeof value === 'object') {
    for (const [k, v] of Object.entries(value)) flatten(v, prefix ? `${prefix}.${k}` : k, out)
  }
  return out
}

const lastKey = (path) => path.split(/[.[\]]/).filter(Boolean).pop() || ''

// 身分證 / 居留證檢查碼：英文字母對應的兩位數
const LETTER_CODE = {
  A: 10, B: 11, C: 12, D: 13, E: 14, F: 15, G: 16, H: 17, I: 34, J: 18, K: 19, L: 20, M: 21,
  N: 22, O: 35, P: 23, Q: 24, R: 25, S: 26, T: 27, U: 28, V: 29, W: 32, X: 30, Y: 31, Z: 33,
}

/**
 * 台灣身分證 / 居留證號是否有效（格式＋檢查碼），用來判斷 OCR 是否讀錯
 * 支援身分證（第二碼 1、2）、新式居留證（8、9）與舊式居留證（第二碼 A–D）
 */
export function isValidTwId(id) {
  const s = String(id || '').toUpperCase()
  if (!TW_ID_RE.test(s)) return false
  const first = LETTER_CODE[s[0]]
  // 舊式居留證第二碼為英文字母：取其對應數字的個位數
  const second = /[A-D]/.test(s[1]) ? LETTER_CODE[s[1]] % 10 : Number(s[1])
  const digits = [Math.floor(first / 10), first % 10, second, ...s.slice(2).split('').map(Number)]
  const weights = [1, 9, 8, 7, 6, 5, 4, 3, 2, 1, 1]
  return digits.reduce((sum, d, i) => sum + d * weights[i], 0) % 10 === 0
}

/** 身分證號遮罩：A123456789 → A123****89（與既有格式一致） */
export function maskId(id) {
  const s = String(id || '').trim()
  if (s.length <= 6) return s.replace(/./g, '*')
  return `${s.slice(0, 4)}${'*'.repeat(s.length - 6)}${s.slice(-2)}`
}

/** 辨識結果的欄位名稱（記錄用，不含值） */
export function describeKeys(recognizedata) {
  return flatten(typeof recognizedata === 'string' ? tryJson(recognizedata) : recognizedata).map(([k]) => k)
}

function tryJson(s) {
  try {
    return JSON.parse(s)
  } catch {
    return s
  }
}

const noData = () => Object.assign(new Error('無法辨識證件資料'), { code: 'NO_DATA' })

/** 依欄位名稱（最後一段，不分大小寫）取第一個有值的欄位 */
const pick = (entries, ...keys) => {
  const want = keys.map((k) => k.toLowerCase())
  return entries.find(([k]) => want.includes(lastKey(k).toLowerCase()))?.[1] || ''
}

// 護照機讀碼以 < 作為分隔與填充：DOE<<JOHN<PAUL → DOE JOHN PAUL
const mrzText = (v) => String(v || '').replace(/</g, ' ').replace(/\s+/g, ' ').trim()

/**
 * 護照（recognize-type: passport，辨識 MRZ 機讀碼）
 *   辨識引擎欄位：Surname、Givenname / GivenNames、DocumentNo（護照號碼）、PersonalNo（台灣護照為身分證號）、
 *   NativeName（台灣護照的中文姓名，需設定 passport-viz 且安裝 Plustek OCR）
 *   姓名：中文姓名 → 英文「姓 名」；號碼：護照號碼 DocumentNo（後端欄位 passport_number）。
 *   PersonalNo 後端不需要，不保留。
 */
function normalizePassport(entries) {
  const native = pick(entries, 'NativeName').replace(/\s+/g, '')
  const english = [pick(entries, 'Surname', 'LastName'), pick(entries, 'GivenNames', 'Givenname', 'GivenName', 'FirstName')]
    .map(mrzText)
    .filter(Boolean)
    .join(' ')
  const name = (HAS_CJK.test(native) && native) || english || native
  const norm = (v) => String(v || '').replace(/[\s<-]/g, '').toUpperCase()
  const passportNo = norm(pick(entries, 'DocumentNo', 'DocumentNumber', 'PassportNo', 'PassportNumber'))
  if (!name && !passportNo) throw noData()
  return { name, idNumber: passportNo ? maskId(passportNo) : '', idNumberFull: passportNo, idValid: false }
}

/**
 * @param {unknown} recognizedata WebFXScan 回傳的辨識資料（物件或 JSON 字串；多頁時為陣列）
 * @param {string} [docType] 辨識類型（twid / passport …），passport 走護照規則
 * @returns {{ name: string, idNumber: string, idNumberFull: string, idValid: boolean }}
 *   idNumber 已遮罩；idNumberFull 為完整證號（護照為護照號碼）；
 *   idValid：台灣身分證 / 居留證格式與檢查碼正確
 * @throws {Error & { code: 'NO_DATA' }}
 */
export function normalizeIdCard(recognizedata, docType = 'twid') {
  const data = typeof recognizedata === 'string' ? tryJson(recognizedata) : recognizedata
  const entries = flatten(data).filter(([, v]) => v !== '')
  if (docType === 'passport') return normalizePassport(entries)

  // 姓名：欄位名稱符合，排除英文名欄位；優先取含中文的值
  const nameCandidates = entries.filter(([k]) => NAME_KEY_RE.test(lastKey(k)) && !NAME_EXCLUDE_RE.test(lastKey(k)))
  const name =
    (nameCandidates.find(([, v]) => HAS_CJK.test(v)) || nameCandidates[0] || [])[1]?.replace(/\s+/g, '') || ''

  // 證號：欄位名稱符合且檢查碼正確 → 任一檢查碼正確的值 → 欄位名稱符合且格式正確 → 任一符合格式 → 欄位名稱符合的值
  const norm = (v) => v.replace(/[\s-]/g, '').toUpperCase()
  const idByKey = entries.filter(([k]) => ID_KEY_RE.test(lastKey(k))).map(([, v]) => norm(v))
  const idNumber =
    idByKey.find(isValidTwId) ||
    entries.map(([, v]) => norm(v)).find(isValidTwId) ||
    idByKey.find((v) => TW_ID_RE.test(v)) ||
    entries.map(([, v]) => norm(v)).find((v) => TW_ID_RE.test(v)) ||
    idByKey.find((v) => /^[A-Z0-9]{6,20}$/.test(v)) ||
    ''

  if (!name && !idNumber) throw noData()
  return { name, idNumber: idNumber ? maskId(idNumber) : '', idNumberFull: idNumber, idValid: isValidTwId(idNumber) }
}
