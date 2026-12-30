<template>
  <button type="button" class="copy-no" title="點一下複製" :aria-label="`複製預約單號 ${value}`" @click.stop="copy">{{ value }}</button>
</template>
<script setup>
/* *****************************************
File: CopyableNo.vue
Author: Callum
Date: 2026-12-29
Description: 點一下就複製的預約單號。點擊不會往外傳，放在可點的列或卡片裡只做複製，不會順便開視窗或選取該列。
內網用 http 開站時瀏覽器沒有 navigator.clipboard，改用「選取後 execCommand('copy')」。
***************************************** */
import { ElMessage } from 'element-plus';
const props = defineProps({
  value: { type: String, required: true },
});
// 暫時的輸入框要放在按鈕旁邊：放到 body 的話，彈出視窗會把焦點搶回去，就複製不到。
function copyBySelection(text, host){
  const field = document.createElement('textarea');
  field.value = text;
  field.setAttribute('readonly', '');
  field.style.cssText = 'position:fixed;top:0;left:0;opacity:0;';
  host.appendChild(field);
  field.select();
  const done = document.execCommand('copy');
  field.remove();
  return done;
}
async function copy(event){
  const button = event.currentTarget;
  let done = false;
  try{
    if(navigator.clipboard){
      await navigator.clipboard.writeText(props.value);
      done = true;
    }
  }catch{
    // 被瀏覽器拒絕時改用下面的方式。
  }
  if(!done){
    done = copyBySelection(props.value, button.parentElement);
    button.focus({ preventScroll: true });
  }
  ElMessage({
    type: done ? 'success' : 'warning',
    message: done ? `已複製預約單號 ${props.value}` : `瀏覽器不允許複製，請手動記下單號 ${props.value}`,
    grouping: true,
  });
}
</script>
<style scoped>
.copy-no{
  padding: 0;
  border: 0;
  background: none;
  font: inherit;
  color: inherit;
  text-align: inherit;
  cursor: pointer;
  text-decoration: underline;
  text-decoration-color: transparent;
  text-underline-offset: 3px;
  transition: color var(--app-transition-duration) var(--app-transition-timing), text-decoration-color var(--app-transition-duration) var(--app-transition-timing);
}
.copy-no:hover{
  color: var(--el-color-primary);
  text-decoration-color: currentColor;
}
.copy-no:focus-visible{
  outline: 2px solid var(--el-color-primary);
  outline-offset: 2px;
}
</style>
