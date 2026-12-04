// 廣告播放時段判斷（斷網時也在本機判斷，規則見後端 docs/ADVERTISEMENT_SYNC.MD 第 4 節）
// schedule 的條件「全部」成立才播放：
//   1. 現在在 start_at～end_at 之間（空值 = 不限）
//   2. 今天的星期在 weekdays 內（1=週一…7=週日，空值 = 每天）
//   3. 現在在 daily_start～daily_end 內（空值 = 全天）；起始大於結束代表跨午夜（例 22:00～06:00），
//      跨午夜時凌晨那一段的星期算前一天

/** 'YYYY-MM-DD HH:mm:ss'（後端時區，與訪客機相同）→ 毫秒；無法解析回傳 NaN */
const parseDateTime = (s) => new Date(String(s).trim().replace(' ', 'T')).getTime()

/** 'HH:mm' → 當天第幾分鐘；無法解析回傳 null */
function parseMinutes(s) {
  const m = /^(\d{1,2}):(\d{2})/.exec(String(s || '').trim())
  return m ? Number(m[1]) * 60 + Number(m[2]) : null
}

/** 1=週一…7=週日 */
const isoWeekday = (d) => d.getDay() || 7

/**
 * @param {{ start_at?, end_at?, daily_start?, daily_end?, weekdays? } | null} schedule
 * @param {number} nowMs 現在時間（已校正時差）
 */
export function isAdScheduled(schedule, nowMs = Date.now()) {
  if (!schedule) return true
  const { start_at: startAt, end_at: endAt, daily_start: dailyStart, daily_end: dailyEnd, weekdays } = schedule

  if (startAt) {
    const t = parseDateTime(startAt)
    if (Number.isFinite(t) && nowMs < t) return false
  }
  if (endAt) {
    const t = parseDateTime(endAt)
    if (Number.isFinite(t) && nowMs > t) return false
  }

  const now = new Date(nowMs)
  const minute = now.getHours() * 60 + now.getMinutes()
  let weekday = isoWeekday(now)

  const s = parseMinutes(dailyStart)
  const e = parseMinutes(dailyEnd)
  if (s !== null && e !== null && s !== e) {
    if (s < e) {
      if (minute < s || minute >= e) return false
    } else if (minute < e) {
      // 跨午夜的凌晨那一段：星期算前一天
      weekday = weekday === 1 ? 7 : weekday - 1
    } else if (minute < s) {
      return false
    }
  } else if (s !== null && e === null) {
    if (minute < s) return false
  } else if (s === null && e !== null) {
    if (minute >= e) return false
  }

  if (Array.isArray(weekdays) && weekdays.length && !weekdays.map(Number).includes(weekday)) return false
  return true
}
