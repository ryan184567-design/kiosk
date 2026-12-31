/* *****************************************
File: guest.js
Author: Callum
Date: 2026-11-19
Description: 訪客管理模組的 API 呼叫封裝(預約、審核、門牌選項)，頁面不直接寫 fetch。
***************************************** */
import { authFetch } from '../stores/auth';
import { failureMessage, postJson, putJson, request } from './http';
import { adaptListItem, adaptRecordDetail, adaptRecordDetailNameId, adaptRecordDetailIdCard, adaptReportDay, adaptReportOverview, adaptRecordItem, adaptRecordStats, buildApprovalDateParams, buildListQuery, buildRecordQuery, countMatching, filterByVisitReason, hasVisitReason, mergeStatusResults, normalizeStatuses } from './guestAdapter';
import { PENDING_STATUSES, REJECTED_STATUS, VISITOR_STATUSES } from '../pages/guest/constants';
import { mondayWeekRange, todayString } from '../pages/guest/format';
// 把查詢參數轉成網址：略過空值，陣列用 key[]=a&key[]=b 的寫法。
function toQuery(params){
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === '') continue;
    if (Array.isArray(value)) {
      value.forEach((v) => search.append(`${key}[]`, v));
    } else {
      search.append(key, value);
    }
  }
  return search.toString();
}
// ─────────────────────────────────────────────────────────────
// 已完成的後端 API
// ─────────────────────────────────────────────────────────────
// GET /api/data-setting/doorplate：受訪公司下拉用(門牌資料，per_page=-1 不分頁)。
export function fetchDoorplates(){
  return request('/api/data-setting/doorplate?per_page=-1', { headers: { Accept: 'application/json' } });
}
// POST /api/guest/applies：新增訪客預約，成功回傳 { reservation_id }(2026-11-24 起後端不再回傳 qr_code、fast_pass_code，要看速通碼請抓詳細資料)。
export function createReservation(payload){
  return postJson('/api/guest/applies', payload);
}
// GET /api/guest/applies/{id}：單筆預約詳細資料(含來訪者、備註、通知設定)。轉成與列表相同的頁面欄位。
export async function fetchReservationDetail(id){
  const result = await request(`/api/guest/applies/${id}`, { headers: { Accept: 'application/json' } });
  if(!result.ok){
    return result;
  }
  return{ ...result, data: adaptListItem(result.data) };
}
// PUT /api/guest/applies/{id}：修改預約(欄位同新增；來訪者整批覆寫；修改後狀態會變成「修改待審核」)。
export function updateReservation(id, payload){
  return putJson(`/api/guest/applies/${id}`, payload);
}
// DELETE /api/guest/applies/{id}：刪除預約單(軟刪除，成功無資料)。後端不限制狀態，已報到的也能刪，
// 所以「哪些狀態可以刪」由頁面把關(見 ReservationCalendar 的 canDelete)。
export function deleteReservation(id){
  return request(`/api/guest/applies/${id}`, { method: 'DELETE', headers: { Accept: 'application/json' } });
}
// PUT /api/guest/applies/{id}/leave：離場預約單。
export function leaveReservation(id){
  return request(`/api/guest/applies/${id}/leave`, { method: 'PUT', headers: { Accept: 'application/json' } });
}
// PUT /api/guest/applies/{id}/extend：延長拜訪結束時間('HH:mm'，只限當天)，後端會一起延長門禁卡的使用時間。需要 api.guest.extend 權限。
export function extendReservation(id, visit_end_time){
  return putJson(`/api/guest/applies/${id}/extend`, { visit_end_time });
}
// GET /api/dictionaries/guest_visit_reason/items：來訪事由字典(預約單的 visit_reason 存項目的 value)。
// 回傳陣列 [{ id, value, label, is_enabled, sort }]；轉換與快取見 pages/guest/useVisitReasons.js。
export function fetchVisitReasonItems(){
  return request('/api/dictionaries/guest_visit_reason/items', { headers: { Accept: 'application/json' } });
}
// ── 證件櫃(GuestSlotController，/api/guest/slots)──
// status：0 未使用、1 使用中。使用狀態平常由訪客機改(報到時占用、離場時釋放)，後臺只做建立、修改與人工釋放。
// GET：全部證件櫃(per_page=-1 不分頁；後端沒有指定排序，由頁面排)。回傳 { items: [{ id, name, reservation_id, remark, status }], total }。
export function fetchSlots(){
  return request('/api/guest/slots?per_page=-1', { headers: { Accept: 'application/json' } });
}
// POST：新增，payload { name, remark }。成功不回傳資料(拿不到新的 id)。
export function createSlot(payload){
  return postJson('/api/guest/slots', payload);
}
// PUT：修改，payload { name, remark, status, reservation_id }。四個都要帶：沒帶 reservation_id 後端會把它清成空的。
export function updateSlot(id, payload){
  return putJson(`/api/guest/slots/${id}`, payload);
}
// DELETE：刪除(軟刪除)。後端說明寫「使用中會拒絕」，但程式沒有檢查，要由頁面把關。
export function deleteSlot(id){
  return request(`/api/guest/slots/${id}`, { method: 'DELETE', headers: { Accept: 'application/json' } });
}
// ── 上傳設定(GuestDashboardReportController：把訪客資料上報到指定的儀錶板網址)──
// GET：目前設定(第一次讀取時後端自動建立預設值)。簽名值不回明文，只有 auth_items[].value_masked。
export function fetchUploadSettings(){
  return request('/api/guest/dashboard-settings', { headers: { Accept: 'application/json' } });
}
// PUT：整份儲存。auth_items 有帶就整串取代；某一組沒帶 value 代表沿用原本「同名稱＋同位置」的值。contents 不能是空陣列。
export function saveUploadSettings(payload){
  return putJson('/api/guest/dashboard-settings', payload);
}
// 連線測試(送一次心跳)。url 省略＝用已儲存的網址；簽名一律用已儲存的。不論成敗都回 200，看 data.success。
export function testUploadConnection(url){
  return postJson('/api/guest/dashboard-settings/test', { url });
}
// 上傳紀錄(新到舊，後端分頁)：notify_type、success(1／0)、is_test(1／0)、date_from、date_to、page、per_page。
export function fetchUploadLogs(params = {}){
  return request(`/api/guest/dashboard-logs?${toQuery(params)}`, { headers: { Accept: 'application/json' } });
}
// ── 資料清除設定(GuestClearController)──
// GET：目前設定 { id, time_type(0日／1月／2年), time_value }；第一次讀取時後端自動建立預設值(180 日)。
export function fetchClearSetting(){
  return request('/api/guest/clear', { headers: { Accept: 'application/json' } });
}
// PUT：time_type 0／1／2、time_value 至少 1；id 用讀取時拿到的 id。
export function saveClearSetting(id, payload){
  return putJson(`/api/guest/clear/${id}`, payload);
}
// ── 資料查閱紀錄(cliffdean，2026-12-22；12-24 改版)：誰在什麼時間看過哪位訪客的證件資料，只增不改、不可刪除 ──
// GET /api/guest/id-view-logs，由新到舊。查詢參數：guest_name(被查看者姓名，模糊)、reservation_id(預約單號，完全比對)、
// user_id(操作者)、action(view_info／view_image 解密查看；view_list／view_detail 列表、詳情顯示脫敏資訊)、
// date_from／date_to(YYYY-MM-DD，查看日期)、page、per_page(最大 200)。
// 回傳 { items, total, per_page, current_page }；items[] 有 user_name、action、result、ip、created_at、reservation_id，
// 以及被查看者快照 guest_name、guest_id_type、guest_id_number_masked(查無資料時為 null)。
export function fetchIdViewLogs(params = {}){
  return request(`/api/guest/id-view-logs?${toQuery(params)}`, { headers: { Accept: 'application/json' } });
}
// 操作者下拉選單：GET /api/guest/id-view-logs/summary(按帳號彙總，權限同查閱紀錄 api.guest.idViewLogs)。
// 列出實際有查閱紀錄的帳號(含公司端口、已移除權限的帳號)。
// 回傳 [{ value: user_id, label: user_name }]；讀取失敗或還沒有任何紀錄時由頁面隱藏這個篩選。
export async function fetchIdViewOperators(){
  const result = await request('/api/guest/id-view-logs/summary?per_page=-1', { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  const options = (result.data?.items || [])
    .filter((u) => u.user_id != null)
    .map((u) => ({ value: u.user_id, label: u.user_name || `帳號 ${u.user_id}` }));
  return{ ok: true, data: options, message: '' };
}
// 待審核(狀態 0 待審核、1 修改待審核)的總筆數，給預約管理「待審核」頁籤、右上角鈴鐺與側邊欄「訪客審核」的紅色數字用。
// 用列表 API 各查一次(每頁只要 1 筆，看 total)，依序查不併發。後端的 GET /api/guest/approvals/data 也有這個數字，但權限碼不同(api.guest.approvalStatus)，能看列表的人不一定有它的權限，所以不改用它。
export async function fetchPendingCount(){
  let count = 0;
  for(const status of [0, 1]){
    const result = await request(`/api/guest/applies?${buildListQuery({ page: 1, per_page: 1 }, status)}`, { headers: { Accept: 'application/json' } });
    if(!result.ok)return result;
    count += result.data.total ?? 0;
  }
  return{ ok: true, data: count, message: '' };
}
// GET /api/guest/applies。後端一次只能查一個狀態，
// 這些細節都收在 guestAdapter.js；這裡只負責呼叫，並把回傳欄位轉成頁面使用的格式。
// 多個狀態時(例如待審核 0、1)依序分次查詢(不要併發：README 提到本機併發請求偶發 500)再合併。
// 「已拒絕(70)」後端 2026-11-25 `2e9d019` 起可以直接查，和其他狀態一樣。
// 後端列表只能依預約日期由新到舊排序；有指定 sort_by('created_at' 申請時間、'reservation_id' 預約單號、'visit' 預約日期)時，
// 一律抓全部回來由前端排序、分頁(見 guestAdapter.mergeStatusResults)。後端有排序參數後改成直接送參數。
// 申請日期(params.created_from／created_to)：預約列表 API 沒有這個參數，只有審核 API 有(見 approvalQuery)。
// 有填申請日期時，先向審核 API 查出符合所有條件的預約單 id，再從預約列表的資料裡只留下這些(所以一定是抓全部再由前端分頁)。
// 來訪事由(params.visit_reason)：兩支 API 都沒有這個參數，由前端比對每筆的 visit_reason(同樣要抓全部再分頁)。
async function fetchReservationsReal(params = {}){
  const statuses = normalizeStatuses(params.status);
  const options = { headers: { Accept: 'application/json' } };
  const filterByCreated = Boolean(params.created_from || params.created_to);
  let keepMatching = (items) => items;
  if(filterByCreated){
    const ids = await fetchApprovalIds(params);
    if(!ids.ok)return ids;
    keepMatching = (items) => items.filter((item) => ids.data.has(item.id));
  }
  const sortLocally = Boolean(params.sort_by) || filterByCreated || hasVisitReason(params.visit_reason);
  if(!sortLocally && statuses.length <= 1){
    const result = await request(`/api/guest/applies?${buildListQuery(params, statuses[0])}`, options);
    if(!result.ok)return result;
    return{ ...result, data: { ...result.data, items: (result.data.items || []).map(adaptListItem) } };
  }
  const itemLists = [];
  // 沒指定狀態(「全部」)時查一次、不帶狀態。
  for(const status of statuses.length ? statuses : ['']){
    const result = await request(`/api/guest/applies?${buildListQuery({ ...params, page: 1, per_page: -1 }, status)}`, options);
    if(!result.ok)return result;
    itemLists.push(filterByVisitReason(keepMatching((result.data.items || []).map(adaptListItem)), params.visit_reason));
  }
  return{ ok: true, data: mergeStatusResults(itemLists, params), message: '' };
}
// 預約列表(預約管理頁用)。params：status(數字或陣列)、keyword(單號／受訪人／來訪者姓名)、
// date_from、date_to(預約日期區間)、page、per_page(-1 不分頁)；
// 選填 sort_by('reservation_id' 預約單號、'visit' 預約日期＋時段)＋ sort_order('asc'／'desc')，
// 不帶＝後端的預約日期由新到舊(後端分頁)；有帶就抓全部由前端排序。
// 回傳 { items, total, per_page, current_page }，每筆已轉成：company_name、floor、guests 等頁面欄位。
export function fetchReservations(params = {}){
  return fetchReservationsReal(params);
}
// 審核頁的列表(2026-11-23 起走真 API)。params 同預約列表：status、keyword、date_from／date_to(來訪日期)、page、per_page，
// 另可帶 created_from／created_to(申請日期)、visit_reason(來訪事由)，兩者的做法見 fetchReservationsReal。
// 依申請時間排序(設計稿)：params.sort_order 'desc'(預設，新到舊)或 'asc'。後端沒有排序參數，由前端排序(見 fetchReservationsReal)。
export function fetchApprovalList(params = {}){
  return fetchReservationsReal({ ...params, sort_by: 'created_at' });
}
// ── 訪客記錄(已報到的預約，狀態 40 在場中、50 已離場)：後端 2026-11-23 完成，全部走真 API ──
// 查詢參數：status(40 或 50，單一值)、date_from、date_to(預約日期)、guest_name、company_name、
// keyword(單號／受訪人／姓名／公司／手機／車牌)、visit_reason、page、per_page(-1 不分頁，最大 200)。
// 排序後端固定「預約日期＋起始時間由新到舊」，沒有排序參數。
// 回傳 { items, total, per_page, current_page }，每筆已轉成頁面欄位(見 guestAdapter.adaptRecordItem)。
// 選填 sort_order：'desc'(預設＝後端順序，來訪時間由新到舊，後端分頁)或 'asc'(舊到新)。
// 後端沒有排序參數，'asc' 時抓全部(per_page=-1)把後端順序整個反過來，再由前端分頁；反轉剛好就是由舊到新，同時間的順序也一致。
export async function fetchVisitRecords(params = {}){
  const ascending = params.sort_order === 'asc';
  const query = ascending ? { ...params, page: undefined, per_page: -1 } : params;
  const result = await request(`/api/guest/records?${buildRecordQuery(query)}`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  const items = (result.data.items || []).map(adaptRecordItem);
  if(!ascending){
    return{ ...result, data: { ...result.data, items } };
  }
  const perPage = Number(params.per_page ?? -1);
  const page = Number(params.page ?? 1);
  items.reverse();
  return{
    ...result,
    data: {
      items: perPage > 0 ? items.slice((page - 1) * perPage, page * perPage) : items,
      total: items.length,
      per_page: perPage,
      current_page: page,
    },
  };
}
// 單筆訪客記錄詳細資料(右側面板用)：多了登記時間、備註、車牌、健康聲明。
export async function fetchVisitRecordDetail(id){
  const result = await request(`/api/guest/records/${id}`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ...result, data: adaptRecordDetail(result.data) };
}
// 單筆訪客記錄詳細資料(右側面板用)：身分證、訪客姓名
export async function fetchVisitRecordDetailNameId(id){
  const result = await request(`/api/guest/records/${id}/id-info`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ...result, data: adaptRecordDetailNameId(result.data) };
}
// 單筆訪客記錄詳細資料(右側面板用)：身分證(圖片)
export async function fetchVisitRecordDetailIdCard(id){
  const result = await request(`/api/guest/records/${id}/id-image`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ...result, data: adaptRecordDetailIdCard(result.data) };
}
// 訪客記錄頁統計卡片：{ today, week, month, completed, today_trend, week_trend, month_trend }。
export async function fetchVisitSummary(){
  const result = await request('/api/guest/records/stats', { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ...result, data: adaptRecordStats(result.data) };
}
// 下載後端產生的檔案(匯出 Excel／PDF)。成功回傳 { ok: true, data: { blob, filename } }，由頁面觸發下載；
// 失敗時後端回的是 JSON，取出錯誤訊息(訊息的分法同 failureMessage)。
async function downloadExport(path, fallbackName){
  let res;
  try{
    res = await authFetch(path);
  }catch{
    return{ ok: false, data: null, message: '無法連線到伺服器，請稍後再試' };
  }
  if(!res.ok || (res.headers.get('Content-Type') || '').includes('application/json')){
    const body = await res.json().catch(() => null);
    return{ ok: false, data: null, message: failureMessage(res, body, '匯出') };
  }
  const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(res.headers.get('Content-Disposition') || '');
  try{
    return{ ok: true, data: { blob: await res.blob(), filename: match ? decodeURIComponent(match[1]) : fallbackName }, message: '' };
  }catch{
    return{ ok: false, data: null, message: '檔案下載中斷，請稍後再試' };
  }
}
// 匯出訪客記錄(符合目前篩選的全部資料，後端上限 5000 筆)。kind：'excel' 或 'pdf'。
export function exportVisitRecords(kind, params = {}){
  const exportCode = kind === 'pdf' ? 2 : 1;
  return downloadExport(`/api/guest/records?${buildRecordQuery({ ...params, export: exportCode, page: undefined, per_page: undefined })}`, `訪客記錄.${kind === 'pdf' ? 'pdf' : 'xlsx'}`);
}
// ── 審核 API(GET /api/guest/approvals)：匯出、申請日期篩選都靠它 ──
// 後端(Michael，2026-11-24 `3547b12`)的 reservation_status 是「群組代碼」，不是狀態碼：
// 傳 0＝待審核＋修改待審核(0、1)、傳 1＝已核准＋修改已核准(10、11)、傳 70＝已拒絕，沒帶＝全部(不限審核狀態)。
// 所以這裡把頁籤的狀態陣列轉成群組代碼：[0,1]→0、[10,11]→1、[70]→70；其他組合後端沒有對應，直接回報，不要默默查出錯的內容。
const APPROVAL_STATUS_GROUPS = { '0,1': 0, '10,11': 1, '70': 70 };
const APPROVAL_GROUP_UNSUPPORTED = '這個狀態組合後端的審核 API 不支援，請改選「全部」';
function approvalStatusGroup(status){
  const statuses = normalizeStatuses(status);
  if(!statuses.length)return{ supported: true, group: undefined };
  const group = APPROVAL_STATUS_GROUPS[[...statuses].sort((a, b) => a - b).join(',')];
  return{ supported: group !== undefined, group };
}
// 審核 API 的查詢字串。params：keyword、date_from／date_to(來訪日期)、created_from／created_to(申請日期)；
// 日期參數的名字與後端 bug 的繞法見 guestAdapter.buildApprovalDateParams。
function approvalQuery(params, group, extra = {}){
  const dates = buildApprovalDateParams({ visit_from: params.date_from, visit_to: params.date_to, created_from: params.created_from, created_to: params.created_to });
  return buildRecordQuery({ ...dates, keyword: params.keyword, status: group, ...extra });
}
// 符合條件的預約單 id(Set)：有填申請日期時，用它從預約列表的資料裡挑出符合的。每頁不限筆數(per_page=-1)。
async function fetchApprovalIds(params){
  const { supported, group } = approvalStatusGroup(params.status);
  if(!supported)return{ ok: false, data: null, message: APPROVAL_GROUP_UNSUPPORTED };
  const result = await request(`/api/guest/approvals?${approvalQuery(params, group, { per_page: -1 })}`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ok: true, data: new Set((result.data.items || []).map((item) => item.id)), message: '' };
}
// 匯出審核列表(`?export=1|2`，後端 2026-11-24 `8b4f5e5` 完成)：條件同審核列表(不含分頁)，上限 5000 筆。
export async function exportApprovals(kind, params = {}){
  // 審核匯出沒有來訪事由參數，照樣匯出會包含所有事由，所以直接說明、不匯出。
  if(hasVisitReason(params.visit_reason)){
    return{ ok: false, data: null, message: '後端的審核匯出不支援來訪事由篩選，請先清除「來訪事由」並按「查詢」，再匯出' };
  }
  const { supported, group } = approvalStatusGroup(params.status);
  if(!supported){
    return{ ok: false, data: null, message: '這個狀態組合後端的審核匯出不支援，請改選「全部」再匯出' };
  }
  const exportCode = kind === 'pdf' ? 2 : 1;
  return downloadExport(`/api/guest/approvals?${approvalQuery(params, group, { export: exportCode })}`, `訪客審核紀錄.${kind === 'pdf' ? 'pdf' : 'xlsx'}`);
}
// 某些狀態、日期、關鍵字條件下的預約總筆數：後端沒有能套用這些條件的統計 API(/approvals/data 不吃篩選條件)，用列表 API 每個狀態各查一次(每頁 1 筆，只看 total)再相加。
// 有填申請日期時，只有審核 API 能篩，改成對它查一次(每頁 1 筆，看 total)。
// 依序查詢、不併發(本機併發請求偶發 500)。
// byGuests 為 true(今日訪客、本週訪客卡片)時算來訪人數：總筆數看不到每筆的人數，改抓全部預約把 guest_count 相加。
async function countReservations(params, byGuests = false){
  if(byGuests){
    // 後端一次只能查一個狀態：不帶狀態抓一次，符合的在前端挑。
    const result = await fetchReservationsReal({ ...params, status: null, page: 1, per_page: -1 });
    if(!result.ok)return result;
    return{ ok: true, data: countMatching(result.data.items, { status: params.status }, true), message: '' };
  }
  if(params.created_from || params.created_to){
    const { supported, group } = approvalStatusGroup(params.status);
    if(!supported)return{ ok: false, data: null, message: APPROVAL_GROUP_UNSUPPORTED };
    const result = await request(`/api/guest/approvals?${approvalQuery(params, group, { page: 1, per_page: 1 })}`, { headers: { Accept: 'application/json' } });
    if(!result.ok)return result;
    return{ ok: true, data: result.data.total ?? 0, message: '' };
  }
  const statuses = normalizeStatuses(params.status);
  let count = 0;
  for(const status of statuses.length ? statuses : ['']){
    const result = await request(`/api/guest/applies?${buildListQuery({ ...params, page: 1, per_page: 1 }, status)}`, { headers: { Accept: 'application/json' } });
    if(!result.ok)return result;
    count += result.data.total ?? 0;
  }
  return{ ok: true, data: count, message: '' };
}
// 統計卡片中算「來訪人數」的(今日訪客、本週訪客)，其餘算預約筆數。
const GUEST_COUNT_CARDS = ['today', 'week'];
// 有選來訪事由時的統計卡片：兩支 API 都不能篩事由，逐張卡片查會重複抓好幾次全部資料，
// 改成把符合共同條件(關鍵字、申請日期、事由)的預約一次抓回來，各張卡片的狀態與來訪日期在前端算。
async function summarizeLocally(params, cards){
  const result = await fetchReservationsReal({ keyword: params.keyword, created_from: params.created_from, created_to: params.created_to, visit_reason: params.visit_reason, per_page: -1 });
  if(!result.ok)return result;
  const summary = {};
  for(const [key, card] of Object.entries(cards)){
    summary[key] = countMatching(result.data.items, card, GUEST_COUNT_CARDS.includes(key));
  }
  return{ ok: true, data: summary, message: '' };
}
// 審核頁統計卡片：{ pending, approved, rejected, today, week }。
// params 是目前列表的查詢條件(status、keyword、date_from、date_to、created_from、created_to、visit_reason，不含分頁)。
// 每張卡片的數字＝「現在點這張卡片，列表會出現幾筆」：狀態卡片不套狀態、日期卡片不套來訪日期(固定算 VISITOR_STATUSES 的人數)，其餘條件(含申請日期、來訪事由)都要套。
// 共 5 張卡片，查詢次數 = 各狀態各一次，每次都是一支列表 API。
export async function fetchApprovalSummary(params = {}){
  const base = { keyword: params.keyword, created_from: params.created_from, created_to: params.created_to };
  const [weekFrom, weekTo] = mondayWeekRange();
  const cards = {
    pending: { ...base, date_from: params.date_from, date_to: params.date_to, status: PENDING_STATUSES },
    approved: { ...base, date_from: params.date_from, date_to: params.date_to, status: [10, 11] },
    rejected: { ...base, date_from: params.date_from, date_to: params.date_to, status: [REJECTED_STATUS] },
    today: { ...base, date_from: todayString(), date_to: todayString(), status: VISITOR_STATUSES },
    week: { ...base, date_from: weekFrom, date_to: weekTo, status: VISITOR_STATUSES },
  };
  if(hasVisitReason(params.visit_reason))return summarizeLocally(params, cards);
  const summary = {};
  for(const [key, cardParams] of Object.entries(cards)){
    const result = await countReservations(cardParams, GUEST_COUNT_CARDS.includes(key));
    if(!result.ok)return result;
    summary[key] = result.data;
  }
  return{ ok: true, data: summary, message: '' };
}
// ── 統計報表(cliffdean，2026-11-23)：資料來自每日統計快取表，只統計已報到(已到、已離場)的預約 ──
// 查詢參數：date_from、date_to(必填，統計期間，最長 731 天)、floor、doorplate_id(公司)、visit_reason(字典數值)。
// 總覽 GET /api/guest/reports → { summary, trend, reasons, floors }(轉換見 guestAdapter.adaptReportOverview)。
export async function fetchReportOverview(params = {}){
  const result = await request(`/api/guest/reports?${toQuery(params)}`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ...result, data: adaptReportOverview(result.data) };
}
// 明細 GET /api/guest/reports/details：每天一筆，可分頁(page、per_page，-1 不分頁)。
export async function fetchReportDaily(params = {}){
  const result = await request(`/api/guest/reports/details?${toQuery(params)}`, { headers: { Accept: 'application/json' } });
  if(!result.ok)return result;
  return{ ...result, data: { ...result.data, items: (result.data.items || []).map(adaptReportDay) } };
}
// 匯出統計明細：kind 'excel' 或 'pdf'，條件同明細(不含分頁)。
export function exportReportDaily(kind, params = {}){
  const exportCode = kind === 'pdf' ? 2 : 1;
  return downloadExport(`/api/guest/reports/details?${toQuery({ ...params, export: exportCode })}`, `訪客統計明細.${kind === 'pdf' ? 'pdf' : 'xlsx'}`);
}
// 核准、拒絕單筆預約：PUT /api/guest/applies/{id}/status。
// 核准傳 1，後端依原狀態轉成 10(待審核→已核准)或 11(修改待審核→修改已核准)；拒絕傳 70(會清除 QR code、速通碼、門禁卡)。
// 後端不檢查原狀態，所以呼叫前頁面要先確認是待審核的預約(已核准的再傳 1 會被改成「修改待審核」)。
export function approveReservation(id){
  return putJson(`/api/guest/applies/${id}/status`, { reservation_status: 1 });
}
export function rejectReservation(id){
  return putJson(`/api/guest/applies/${id}/status`, { reservation_status: REJECTED_STATUS });
}

// GET /api/guest/applies/bell：訪客時間快結束的名單(今天在場中、預計離場時間在系統設定的提醒分鐘數內或已超過；分鐘數見系統設定「訪客管理」分頁，預設 10)，給右上角鈴鐺用。
// 用 request()：連不上、後端回 500 頁面時也只會回 { ok: false }，不會丟例外讓鈴鐺面板整個壞掉。
export async function fetchGuestBell(){
  const result = await request('/api/guest/applies/bell', { headers: { Accept: 'application/json' } });
  return result.ok ? { ...result, data: result.data || [] } : result;
}
