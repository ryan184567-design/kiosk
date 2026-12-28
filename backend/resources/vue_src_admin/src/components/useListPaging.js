/* *****************************************
File: useListPaging.js
Author: Callum
Date: 2026-12-28
Description: 一次載回全部資料的列表，在前端做關鍵字搜尋與分頁(使用者、角色、資料字典、端口共用)。
***************************************** */
import { computed, ref, watch } from 'vue';
export const PAGE_SIZE = 10;
// rows：全部資料的 ref；textsOf：回傳這一筆可以被搜尋的文字陣列。
export function useListPaging(rows, textsOf){
  const keyword = ref('');
  const page = ref(1);
  const visibleRows = computed(() => {
    const text = keyword.value.trim().toLowerCase();
    if(!text) return rows.value;
    return rows.value.filter((row) => textsOf(row).some((v) => String(v ?? '').toLowerCase().includes(text)));
  });
  const pageRows = computed(() => visibleRows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE));
  watch(keyword, () => { page.value = 1; });
  // 刪除或搜尋後目前頁超出範圍時，退回最後一頁。
  watch(() => visibleRows.value.length, (total) => { page.value = Math.min(page.value, Math.max(1, Math.ceil(total / PAGE_SIZE))); });
  return { keyword, page, visibleRows, pageRows };
}
