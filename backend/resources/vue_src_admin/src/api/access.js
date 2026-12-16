/* *****************************************
File: access.js
Author: Callum
Date: 2026-11-27
Description: 門禁管理模塊的 API 呼叫封裝（訪客卡、樓層門禁權限、門禁 API 網址）。
***************************************** */
import { authFetch } from '../stores/auth';
import { failureMessage, postJson, putJson, request } from './http';
const GET = { headers: { Accept: 'application/json' } };
const DELETE = { method: 'DELETE', headers: { Accept: 'application/json' } };
// ── 門禁 API 網址（/api/access/api）──
// GET：{ items: [{ id, name, url, status }], total }。
export function fetchAccessApis(){
  return request('/api/access/api?per_page=-1', GET);
}
// POST：{ name, url }，新增後狀態固定為 1。
export function createAccessApi(payload){
  return postJson('/api/access/api', payload);
}
// PUT：{ name, url, status }。
export function updateAccessApi(id, payload){
  return putJson(`/api/access/api/${id}`, payload);
}
export function deleteAccessApi(id){
  return request(`/api/access/api/${id}`, DELETE);
}
// ── 訪客卡（/api/access/cards）──
// GET：{ items: [{ id, card_number, status, person_id, reserve_date, reservation_id }], total }。status：0 未使用、1 使用中。
// reservation_id 是使用中的預約單號；手動改狀態不會清掉它。
export function fetchCards(){
  return request('/api/access/cards?per_page=-1', GET);
}
// POST：{ card_number: '1～10 位數字' }。
export function createCard(cardNumber, personId){
  return postJson('/api/access/cards', { card_number: cardNumber, person_id: personId });
}
// PUT：{ status, reserve_date }。改成未使用時後端會清掉啟用日期。
export function updateCard(id, payload){
  return putJson(`/api/access/cards/${id}`, payload);
}
// DELETE：使用中的卡片後端會擋下。
export function deleteCard(id){
  return request(`/api/access/cards/${id}`, DELETE);
}
// ── 樓層門禁權限（/api/access/floor）──
// GET：{ floor: [設定列表], elevator: [{ deviceId, floors: [{ Floor, Label }] }], device, schedule, organizeList }。
// device／schedule／organizeList 是門禁主機的原始欄位（DeviceId、ScheduleId 等大寫開頭）。
export function fetchFloorAccesses(){
  return request('/api/access/floor', GET);
}
// GET 單筆：後端直接回傳資料本身，沒有包 { status, data }（裡面的 status 是啟用狀態），所以不能用共用的 request。
export async function fetchFloorAccess(id){
  let res;
  try{
    res = await authFetch(`/api/access/floor/${id}`, GET);
  }catch{
    return{ ok: false, data: null, message: '無法連線到伺服器，請稍後再試' };
  }
  const body = await res.json().catch(() => null);
  // 之後後端若改成標準格式（資料放在 data 裡）也能讀。
  const data = body?.data ?? body;
  if(res.ok && data?.id){
    return{ ok: true, data, message: '' };
  }
  return{ ok: false, data: null, message: failureMessage(res, body, '讀取') };
}
// POST：{ floor, control_list, floor_list, remark }，兩個 list 是 JSON 字串。
export function createFloorAccess(payload){
  return postJson('/api/access/floor', payload);
}
// PUT：欄位同新增，另外 body 一定要帶 id（後端的驗證規則要求）。
export function updateFloorAccess(id, payload){
  return putJson(`/api/access/floor/${id}`, { ...payload, id });
}
export function deleteFloorAccess(id){
  return request(`/api/access/floor/${id}`, DELETE);
}
