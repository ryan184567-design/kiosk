/* *****************************************
File: dialogOrigin.js
Author: Callum
Date: 2026-12-28
Description: 彈出視窗(el-dialog)從「按下去的那顆按鈕」長出來，關閉時往同一個位置縮回去。
樣式在 styles/base.css(.dialog-fade-*)，這裡只負責記住按鈕的位置，並在視窗打開的那一刻
把座標寫到視窗外層(.el-overlay)的 --dlg-x／--dlg-y。
***************************************** */
// 視窗是點了按鈕之後才打開的，但有時要先等 API 回來(例如查看證件)，所以點擊位置記一小段時間；
// 超過就當作不是點擊開的(例如網址帶參數自動打開)，從畫面中央長出來。
const CLICK_TTL = 10000;
const CLICKABLE = 'button, a[href], [role="button"], .el-button, .el-link';
let last = null;
function rememberClick(event){
  const target = event.target;
  if(!(target instanceof Element)) return;
  const control = target.closest(CLICKABLE);
  if(control){
    // 以整顆按鈕的中心為準(鍵盤按 Enter／空白鍵也會有 click，這時沒有滑鼠座標)。
    const rect = control.getBoundingClientRect();
    last = { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2, at: Date.now() };
  }else if(event.detail > 0){
    last = { x: event.clientX, y: event.clientY, at: Date.now() };
  }
}
function stamp(overlay){
  if(!overlay.querySelector('.el-overlay-dialog')) return;
  if(last && Date.now() - last.at < CLICK_TTL){
    overlay.style.setProperty('--dlg-x', `${Math.round(last.x)}px`);
    overlay.style.setProperty('--dlg-y', `${Math.round(last.y)}px`);
  }else{
    overlay.style.removeProperty('--dlg-x');
    overlay.style.removeProperty('--dlg-y');
  }
}
const HIDDEN = /display:\s*none/;
export function installDialogOrigin(){
  document.addEventListener('click', rememberClick, true);
  const observer = new MutationObserver((records) => {
    for(const record of records){
      if(record.type === 'childList'){
        // 第一次打開時視窗才被建立，並直接接在 body 底下。
        record.addedNodes.forEach((node) => {
          if(node instanceof Element && node.classList.contains('el-overlay')) stamp(node);
        });
      }else{
        // 之後開關只是 display 切換：只處理「從隱藏變成顯示」那一下。
        const { target, oldValue } = record;
        if(target.classList.contains('el-overlay') && HIDDEN.test(oldValue || '') && target.style.display !== 'none') stamp(target);
      }
    }
  });
  observer.observe(document.body, { childList: true });
  observer.observe(document.body, { subtree: true, attributes: true, attributeFilter: ['style'], attributeOldValue: true });
}
