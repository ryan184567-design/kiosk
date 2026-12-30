/* *****************************************
File: useDiscardGuard.js
Author: Callum
Date: 2026-12-29
Description: 表單視窗的關閉規則(el-dialog 的 before-close)：
- 沒改過任何東西：點背景、按 Esc 直接關。
- 改過了：點背景、按 Esc 先問「要放棄修改嗎」。
- 按右上角 ✕ 或下方「取消」是刻意的動作，直接關。
- 儲存中(busy)：點背景、Esc、✕ 都不關。
***************************************** */
import { onBeforeUnmount, watch } from 'vue';
import { ElMessageBox } from 'element-plus';
// 「改過了沒」要跟原始內容比。原始內容在打開視窗後、使用者第一次操作前才記下來：
// 這時資料已經載入、欄位元件也整理過值了(例如字串轉數字)，不會把它們誤判成使用者改的。
const guards = new Set();
// before-close 分不出是 ✕、背景還是 Esc，所以自己記最後一次點的是不是 ✕。
let closeButtonClicked = false;
let listening = false;
function rememberAll(){
  guards.forEach((remember) => remember());
}
function listen(){
  if(listening) return;
  listening = true;
  // 用擷取階段：要趕在欄位的值被改掉之前。dragenter 是拖檔案進上傳區。
  ['pointerdown', 'keydown', 'dragenter'].forEach((type) => document.addEventListener(type, rememberAll, true));
  document.addEventListener('click', (event) => {
    closeButtonClicked = event.target instanceof Element && Boolean(event.target.closest('.el-dialog__headerbtn'));
  }, true);
  document.addEventListener('keydown', (event) => {
    if(event.key === 'Escape') closeButtonClicked = false;
  }, true);
}
// visible：回傳視窗是否開著。snapshot：回傳表單內容(可轉成 JSON 的值)。
// loading：資料還在載入時不記原始內容；busy：儲存中。
export function useDiscardGuard(visible, snapshot, { loading, busy } = {}){
  let original = null;
  let asking = false;
  const serialize = () => JSON.stringify(snapshot());
  const remember = () => {
    if(original === null && visible() && !loading?.()) original = serialize();
  };
  listen();
  guards.add(remember);
  onBeforeUnmount(() => guards.delete(remember));
  watch(visible, (open) => {
    if(open) original = null;
  }, { flush: 'sync' });
  return async function beforeClose(done){
    if(busy?.() || asking) return;
    if(closeButtonClicked || original === null || serialize() === original){
      done();
      return;
    }
    asking = true;
    try{
      await ElMessageBox.confirm('填寫的內容還沒儲存，關閉後會消失。', '要放棄修改嗎？', {
        type: 'warning',
        confirmButtonText: '放棄修改',
        cancelButtonText: '繼續填寫',
      });
      done();
    }catch{
      // 繼續填寫
    }
    asking = false;
  };
}
