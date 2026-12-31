/* *****************************************
File: expiringText.js
Author: Callum
Date: 2026-12-28
Description: 「訪客已超時／即將結束」的時間判斷與顯示文字，通知鈴鐺和儀表板共用。
***************************************** */
// 預計離場的時間點(毫秒)。visit_date 是 'YYYY-MM-DD'、visit_end_time 是 'HH:mm'，當本地時間解析；讀不懂回 NaN。
export function visitEndTime(item){
  return new Date(`${item.visit_date}T${String(item.visit_end_time ?? '').slice(0, 5)}:00`).getTime();
}
// 「預計 18:00 離場」。不是今天的那一筆要寫出日期(跨年再加年份)，否則看起來像今天。
export function describePlannedLeave(item, now){
  const time = String(item.visit_end_time ?? '').slice(0, 5) || '—';
  const [year, month, day] = String(item.visit_date ?? '').slice(0, 10).split('-');
  if(!day) return `預計 ${time} 離場`;
  const today = new Date(now);
  const sameYear = Number(year) === today.getFullYear();
  if(sameYear && Number(month) === today.getMonth() + 1 && Number(day) === today.getDate()) return `預計 ${time} 離場`;
  return `預計 ${sameYear ? '' : `${year}/`}${month}/${day} ${time} 離場`;
}
export function describeRemaining(item, now){
  const ms = visitEndTime(item) - now;
  return Number.isNaN(ms) ? '' : `還剩 ${Math.max(1, Math.ceil(ms / 60000))} 分鐘`;
}
export function describeOverdue(item, now){
  const minutes = Math.floor((now - visitEndTime(item)) / 60000);
  if(Number.isNaN(minutes)) return '';
  if(minutes < 1) return '剛超過';
  if(minutes < 60) return `已超過 ${minutes} 分鐘`;
  // 超過一天只寫天數：幾百個小時看不出是多久。
  if(minutes >= 1440) return `已超過 ${Math.floor(minutes / 1440)} 天`;
  const rest = minutes % 60;
  return `已超過 ${Math.floor(minutes / 60)} 小時${rest ? ` ${rest} 分鐘` : ''}`;
}
export function visitorName(item){
  const name = item.guests?.[0]?.name || '(未填姓名)';
  const count = item.guest_count ?? item.guests?.length ?? 1;
  return count > 1 ? `${name} 等 ${count} 人` : name;
}
export function visitorHost(item){
  const company = item.company_name || '(未指定受訪公司)';
  return item.floor ? `${company} ${item.floor}F` : company;
}
