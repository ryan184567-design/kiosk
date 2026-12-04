/* *****************************************
File: adSchedule.js
Author: Callum
Date: 2026-12-04
Description: 廣告播放設定的顯示文字與目前播放狀態。判斷規則照 backend/docs/ADVERTISEMENT_SYNC.MD 第 4 節。
***************************************** */
const WEEKDAY_NAMES = ['', '一', '二', '三', '四', '五', '六', '日'];
const pad = (n) => String(n).padStart(2, '0');
// 後端時間是臺北時間的 "YYYY-MM-DD HH:mm:ss" 字串，這裡用瀏覽器本地時間轉成同樣格式直接比字串。
const toStamp = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
// 星期 1=週一…7=週日
const weekdayOf = (date) => date.getDay() || 7;
// 現在是否在每日時段與星期內。開始比結束晚代表跨午夜，凌晨那一段的星期要算前一天。
function inDailyWindow(ad, now){
  const time = `${pad(now.getHours())}:${pad(now.getMinutes())}`;
  const days = ad.weekdays || [];
  const dayMatches = (date) => !days.length || days.includes(weekdayOf(date));
  const { daily_start: start, daily_end: end } = ad;
  if(!start || !end) return dayMatches(now);
  if(start <= end) return time >= start && time <= end && dayMatches(now);
  if(time >= start) return dayMatches(now);
  if(time > end) return false;
  const yesterday = new Date(now);
  yesterday.setDate(yesterday.getDate() - 1);
  return dayMatches(yesterday);
}
// 依啟用開關與播放時間推算的狀態(不是訪客機實際回報)。type 是 el-tag 的顏色。
export function playStatus(ad, now = new Date()){
  if(!ad.is_enabled) return { label: '已停用', type: 'info' };
  const stamp = toStamp(now);
  if(ad.end_at && ad.end_at < stamp) return { label: '已過期', type: 'danger' };
  if(ad.start_at && ad.start_at > stamp) return { label: '未開始', type: 'primary' };
  return inDailyWindow(ad, now) ? { label: '播放中', type: 'success' } : { label: '非播放時段', type: 'warning' };
}
// 日期只在時間不是整天的起訖(00:00／23:59)時才附上幾點幾分。
function dayText(value, wholeDayTime){
  const date = value.slice(0, 10).replace(/-/g, '/');
  const time = value.slice(11, 16);
  return !time || time === wholeDayTime ? date : `${date} ${time}`;
}
export function periodText(ad){
  const start = ad.start_at ? dayText(ad.start_at, '00:00') : '';
  const end = ad.end_at ? dayText(ad.end_at, '23:59') : '';
  if(start && end) return `${start} ～ ${end}`;
  if(start) return `${start} 起`;
  if(end) return `到 ${end} 止`;
  return '期間不限';
}
export function repeatText(ad){
  const { daily_start: start, daily_end: end } = ad;
  const daily = start && end ? `${start}～${end < start ? '隔日 ' : ''}${end}` : '全天';
  const days = ad.weekdays?.length ? `週${ad.weekdays.map((d) => WEEKDAY_NAMES[d]).join('、')}` : '每天';
  return `${daily}・${days}`;
}
