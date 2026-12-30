/* *****************************************
File: noMailNotice.js
Author: Callum
Date: 2026-12-29
Description: 拒絕、取消預約時的確認訊息：後端不會寄信通知訪客，提醒操作的人自行聯絡(公司入口的訪客審核、預約管理用)。
***************************************** */
import { h } from 'vue';
import { fetchReservationDetail } from '../../api/guest';
const NO_MAIL_NOTE = '系統不會寄信通知訪客，如需告知請自行聯絡。';
// 要列出第一位訪客的聯絡方式；列表資料沒有 Email，所以讀預約單詳細資料(讀不到就用手上這筆的)。
export async function fetchFirstGuest(row){
  const result = await fetchReservationDetail(row.id);
  return(result.ok ? result.data.guests?.[0] : null) || row.guests?.[0] || null;
}
// question下面接提醒；有給guest才列聯絡方式(一次處理多筆時不列)。
export function noMailMessage(question, guest){
  const lines = [h('div', question), h('div', NO_MAIL_NOTE)];
  if(guest){
    lines.push(
      h('div', `訪客：${guest.name || '—'}`),
      h('div', `手機：${guest.phone || '—'}`),
      h('div', `Email：${guest.email || '—'}`),
    );
  }
  return h('div', lines);
}
