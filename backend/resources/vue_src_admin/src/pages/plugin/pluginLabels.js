/* *****************************************
File: pluginLabels.js
Author: Callum
Date: 2026-12-29
Description: 外掛在畫面上的名稱、用途與啟用／停用前的提醒。鍵是「分類.代碼」；
沒列到的外掛用後端給的品牌版本與分類名稱。
- AD／LDAP：後端的登入流程還沒有呼叫這個外掛(PluginManager 沒有人用)，接上之後要改這裡的文字。
- SSO：只多一個 /sso/callback 登入入口，帳號密碼登入不受影響。
***************************************** */

const PLUGIN_META = {
  'ad.ldap_v1': {
    name: '公司帳號登入（AD／LDAP）',
    description: '用公司網域的帳號密碼驗證身分。登入畫面目前還沒有接上這個功能，啟用後不會有作用。',
    enableText: '登入畫面目前還沒有接上這個功能，啟用後不會改變登入方式。',
    disableText: '已填寫的設定會保留。',
  },
  'sso.jwt_exchange': {
    name: '單一登入（SSO）',
    description: '從公司既有的系統導向過來，不用再輸入一次密碼。',
    enableText: '啟用後立即生效，公司既有的系統就能帶使用者直接登入；帳號密碼登入不受影響。第一次啟用請接著到「設定」填寫，填好之前單一登入不會成功。',
    disableText: '停用後就不能再從公司既有的系統直接登入；帳號密碼登入不受影響。已填寫的設定會保留。',
    hiddenFields: ['sso_enabled', 'sso_driver'], // 啟用／停用由卡片上的按鈕控制
  },
};

export function pluginMeta(group, entry) {
  return {
    name: entry.brand ? `${entry.brand} ${entry.version}` : entry.key,
    description: group.function_name,
    enableText: '啟用後立即生效。',
    disableText: '停用後立即生效，已填寫的設定會保留。',
    hiddenFields: [],
    ...PLUGIN_META[`${group.function}.${entry.key}`],
  };
}
