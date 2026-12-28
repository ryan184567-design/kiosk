/* *****************************************
File: scopeLabels.js
Author: Callum
Date: 2026-12-28
Description: 廠商 App 權限代碼的中文名稱。後端 factory_scopes 的 name 目前是空的，由前端對照
各模組 routes 掛的 factory.scope:xxx 補上；後端之後有給 name 就以後端為準。沒列到的代碼直接顯示代碼。
***************************************** */

export const MODULE_LABELS = {
  guest: '訪客管理',
  advertisement: '廣告管理',
  data_setting: '基本資料設定',
};

const SCOPE_LABELS = {
  'data_setting.doorplate.index': '讀取公司清單與來訪事由',
  'guest.apply.read': '用速通碼查詢預約',
  'guest.apply.data': '查詢當日預約單',
  'guest.apply.create': '現場登記',
  'guest.apply.createoffline': '補傳離線時的現場登記',
  'guest.apply.done': '訪客報到',
  'guest.apply.doneoffline': '補傳離線時的報到資料',
  'guest.apply.leave': '訪客離場',
  'guest.apply.slot': '讀取證件櫃清單',
  'guest.apply.card': '查詢特殊門禁卡',
  'guest.kiosk.heartbeat': '回報連線狀態',
  'guest.kiosk.fault': '回報硬體故障',
  'advertisement.sync': '同步廣告清單',
  'advertisement.file': '下載廣告檔案',
};

export const moduleLabel = (code) => MODULE_LABELS[code] || code;
export const scopeLabel = (code, name) => name || SCOPE_LABELS[code] || code;

// 已授權的代碼整理成「模組 → 能做的事」。回傳 { all, groups: [{ module, label, everything, actions }] }。
export function describeScopes(scopes){
  if(scopes.includes('*')) return { all: true, groups: [] };
  const groups = new Map();
  for(const code of scopes){
    const module = code.split('.')[0];
    if(!groups.has(module)) groups.set(module, { module, label: moduleLabel(module), everything: false, actions: [] });
    if(code === `${module}.*`) groups.get(module).everything = true;
    else groups.get(module).actions.push(scopeLabel(code));
  }
  // 依 MODULE_LABELS 的順序排，沒列到的放最後。
  const order = Object.keys(MODULE_LABELS);
  const rank = (module) => (order.includes(module) ? order.indexOf(module) : order.length);
  return { all: false, groups: [...groups.values()].sort((a, b) => rank(a.module) - rank(b.module)) };
}
