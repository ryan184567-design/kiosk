/* *****************************************
File: dialogScrollReset.js
Author: Callum
Date: 2026-12-04
Description: 懸浮視窗(el-dialog)重新打開時，內容捲回最上面。視窗關掉只是隱藏、不會重建，
內容區可以捲動之後(見 styles/base.css)，再開會停在上次捲到的位置，所以在這裡統一處理。
***************************************** */
const HIDDEN = /display:\s*none/;
export function installDialogScrollReset(){
  const observer = new MutationObserver((records) => {
    for(const { target, oldValue } of records){
      // 只處理「視窗外層從隱藏變成顯示」這一下。
      if(!target.classList.contains('el-overlay') || !HIDDEN.test(oldValue || '') || target.style.display === 'none') continue;
      target.querySelectorAll('.el-dialog__body').forEach((body) => { body.scrollTop = 0; });
    }
  });
  observer.observe(document.body, { subtree: true, attributes: true, attributeFilter: ['style'], attributeOldValue: true });
}
