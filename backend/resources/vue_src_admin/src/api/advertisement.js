/* *****************************************
File: advertisement.js
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 廣告管理的 API 呼叫封裝（後端 app/Api/Advertisement），頁面不直接寫 fetch。
欄位說明見 Swagger（標籤 Advertisement）；訪客機同步方式見 backend/docs/ADVERTISEMENT_SYNC.MD。
***************************************** */
import { authFetch } from '../stores/auth';
import { failureMessage, putJson, request } from './http';

const ACCEPT_JSON = { Accept: 'application/json' };

// 上傳素材要用 multipart/form-data：不能自己設 Content-Type（瀏覽器要帶 boundary），
// 所以不走 postJson。陣列欄位用 weekdays[]、kiosk_ids[] 的寫法。
function toFormData(fields){
  const form = new FormData();
  for (const [key, value] of Object.entries(fields)) {
    if (value === undefined || value === null || value === '') continue;
    if (Array.isArray(value)) {
      value.forEach((v) => form.append(`${key}[]`, v));
    } else if (typeof value === 'boolean') {
      form.append(key, value ? '1' : '0');
    } else {
      form.append(key, value);
    }
  }
  return form;
}

async function postForm(path, fields){
  let res;
  try {
    res = await authFetch(path, { method: 'POST', headers: ACCEPT_JSON, body: toFormData(fields) });
  } catch {
    return { ok: false, data: null, message: '無法連線到伺服器，請稍後再試' };
  }
  const body = await res.json().catch(() => null);
  // 超過上傳大小限制時，後端(2026-12-04 `9bb158b` 起)會在 error_message 說明目前上限，直接用它；
  // 被網頁伺服器(例如 nginx)先擋下的 413、或回應內容根本不是 JSON 時沒有說明，才用這裡的訊息。
  if (!body?.error_message && (res.status === 413 || (!body && res.ok))) {
    return { ok: false, data: null, message: '檔案超過伺服器目前允許的上傳大小，請系統管理員調高限制（PHP 的 upload_max_filesize、post_max_size）' };
  }
  return body?.status
    ? { ok: true, data: body.data, message: '' }
    : { ok: false, data: null, message: failureMessage(res, body, '上傳') };
}

// GET /api/advertisements：依播放順序列出（params：page、per_page（-1＝全部）、media_type、is_enabled、keyword）
export function fetchAdvertisements(params = {}){
  const query = new URLSearchParams({ per_page: -1, ...params }).toString();
  return request(`/api/advertisements?${query}`, { headers: ACCEPT_JSON });
}

// GET /api/advertisements/{id}
export function fetchAdvertisement(id){
  return request(`/api/advertisements/${id}`, { headers: ACCEPT_JSON });
}

// POST /api/advertisements：新增（上傳素材）。fields：file（File，必填）、title（必填）、duration、is_enabled、
// start_at、end_at（YYYY-MM-DD HH:mm:ss）、daily_start、daily_end（HH:mm，需成對）、weekdays（1～7 陣列）、kiosk_ids（陣列）。
export function createAdvertisement(fields){
  return postForm('/api/advertisements', fields);
}

// PUT /api/advertisements/{id}：修改名稱與播放設定（不含素材與順序）。只會更新有傳的欄位，傳 null 代表清除。
export function updateAdvertisement(id, payload){
  return putJson(`/api/advertisements/${id}`, payload);
}

// POST /api/advertisements/{id}/file：替換素材（file）。
export function replaceAdvertisementFile(id, file){
  return postForm(`/api/advertisements/${id}/file`, { file });
}

// PUT /api/advertisements/order：調整播放順序，ids 依希望的播放順序排列（拖曳後送出完整清單）。
export function reorderAdvertisements(ids){
  return putJson('/api/advertisements/order', { ids });
}

// DELETE /api/advertisements/{id}：刪除（同時移除素材檔案）。
export function deleteAdvertisement(id){
  return request(`/api/advertisements/${id}`, { method: 'DELETE', headers: ACCEPT_JSON });
}

// GET /api/advertisements/{id}/file：預覽素材。這支要帶登入 Token，<img>、<video> 的 src 不能直接用，
// 要用 authFetch 取回 blob 再 URL.createObjectURL；用完記得 URL.revokeObjectURL。
export async function fetchAdvertisementBlobUrl(id){
  try {
    const res = await authFetch(`/api/advertisements/${id}/file`);
    if (!res.ok) return { ok: false, data: null, message: '素材載入失敗' };
    return { ok: true, data: URL.createObjectURL(await res.blob()), message: '' };
  } catch {
    return { ok: false, data: null, message: '無法連線到伺服器，請稍後再試' };
  }
}
