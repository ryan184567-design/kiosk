/* *****************************************
File: dataSetting.js
Author: Callum
Date: 2026-11-26
Description: 基本資料設定模組（門牌）的 API 呼叫封裝。
***************************************** */
// 後端 DataSettingController。目前的能力：門牌可查詢／新增／修改／刪除（棟別、樓層的 API 後端已移除）。
import { postJson, request } from './http';
const GET = { headers: { Accept: 'application/json' } };
// 全部門牌（預設不分頁）：{ items: [{ id, doorplate, floor, household, company_name, status }], total }。
export function fetchDoorplateList(){
  return request('/api/data-setting/doorplate', GET);
}
// 新增門牌：{ doorplate, floor, household, company_name }，新增後狀態固定是啟用。
export function addDoorplate(payload){
  return postJson('/api/data-setting/doorplate/create', payload);
}
// 修改門牌：{ id, doorplate, floor, household, company_name, status }，全部必填。
export function updateDoorplate(payload){
  return postJson('/api/data-setting/doorplate/update', payload);
}
export function deleteDoorplate(id){
  return postJson('/api/data-setting/doorplate/delete', { id });
}
