// 報到（POST /guest/done）時附上證件資料：證件類型、完整證號 / 護照號碼與證件影像
//
// 前端只帶 id_card（本機專用，不會送到後端）：
//   { scan_id }               掃描取得：本機服務取出暫存的完整證號、影像與證件類型（見 server/idscanner/index.js）
//   { id_number, doc_type }   手動輸入：訪客自行輸入的號碼與所選證件類型，沒有影像
// 由這裡換成後端欄位（後端 /api/factory/guest/done 規格）：
//   guest_id_type    證件類型：twid（身分證，預設）| insurance（健保卡）| passport（護照）；其他值後端回 422
//   guest_id_number  證件號碼，twid / insurance 使用（最長 20 字）
//   passport_number  護照號碼，guest_id_type 為 passport 時必填（最長 30 字，未帶回 422）
//   guest_id_image   證件影像 base64（JPEG / PNG）
//   後端總開關 GUEST_ID_STORE_ENABLED 關閉時號碼與影像不落地，接口照常成功。
// ※ 完整號碼與影像不可寫入記錄。

export const FIELDS = {
  docType: 'guest_id_type', // 證件類型（值見 DOC_TYPE_VALUES）
  idNumber: 'guest_id_number', // 身分證 / 居留證號（twid、insurance）
  passportNumber: 'passport_number', // 護照號碼（passport）
  image: 'guest_id_image', // 證件影像：base64 JPG（不含 data:image/jpeg;base64, 前綴）
}

/** 證件類型送後端的值 */
export const DOC_TYPE_VALUES = {
  twid: 'twid', // 台灣身分證
  insurance: 'insurance', // 健保卡
  passport: 'passport', // 護照
}

/**
 * 證件類型與號碼 → 後端欄位：護照號碼放 passport_number，其他放 guest_id_number
 * 沒有號碼時不帶證件類型（避免 passport 缺 passport_number 被後端拒絕，整筆報到失敗）
 */
function numberFields(docType, number) {
  const value = String(number || '').trim().toUpperCase()
  if (!value) return {}
  const type = DOC_TYPE_VALUES[docType]
  const key = type === DOC_TYPE_VALUES.passport ? FIELDS.passportNumber : FIELDS.idNumber
  return { ...(type && { [FIELDS.docType]: type }), [key]: value }
}

/**
 * 移除本機專用的 id_card，依其內容加上後端證件欄位
 * @param {object} body  前端送來的請求內容
 * @param {{ getScan: (scanId: string) => ({ idNumber: string, image: string, docType: string } | null) } | null} scanner
 * @returns {{ body: object, scanId: string | null, missing: boolean }}
 *   scanId：用到的掃描資料（報到成功後清除）；missing：帶了 scan_id 但暫存資料已過期或不存在
 */
export function applyIdCardFields(body, scanner) {
  const { id_card: idCard, ...rest } = body && typeof body === 'object' ? body : {}
  if (!idCard || typeof idCard !== 'object') return { body: rest, scanId: null, missing: false }

  if (idCard.scan_id) {
    const scan = scanner?.getScan(idCard.scan_id)
    if (!scan) return { body: rest, scanId: null, missing: true }
    return {
      body: {
        ...rest,
        ...numberFields(scan.docType, scan.idNumber),
        ...(scan.image && { [FIELDS.image]: scan.image }),
      },
      scanId: String(idCard.scan_id),
      missing: false,
    }
  }

  return { body: { ...rest, ...numberFields(idCard.doc_type, idCard.id_number) }, scanId: null, missing: false }
}

/** 從請求內容移除本機專用的 id_card（離線處理時使用：離線報到不保存證件資料） */
export const stripIdCard = (body) => {
  if (!body || typeof body !== 'object' || !('id_card' in body)) return body
  const { id_card: _omit, ...rest } = body
  return rest
}
