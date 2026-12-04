/* *****************************************
File: useAdThumbs.js
Author: Callum
Date: 2026-12-04
Description: 廣告列表的影像縮圖。素材要帶登入 Token 才能下載，所以抓成 blob: 網址；後端沒有小圖接口，下載的是原檔，
因此一次最多抓兩個。影音檔可能很大，不下載(列表顯示圖示)。
***************************************** */
import { onBeforeUnmount, reactive, watch } from 'vue';
import { fetchAdvertisementBlobUrl } from '../../api/advertisement';
const PARALLEL = 2;
// 後端列表沒有給素材雜湊，用大小與原始檔名判斷素材有沒有換過。
const keyOf = (ad) => `${ad.file_size}:${ad.original_name}`;
export function useAdThumbs(items){
  const thumbs = reactive({}); // 廣告 id → { key, url, failed }
  const queue = [];
  let running = 0;
  let disposed = false;
  function drop(id){
    if(thumbs[id]?.url) URL.revokeObjectURL(thumbs[id].url);
    delete thumbs[id];
  }
  function pump(){
    while(!disposed && running < PARALLEL && queue.length){
      const { id, entry } = queue.shift();
      if(thumbs[id] !== entry) continue; // 排隊期間已經刪除或換素材
      running += 1;
      fetchAdvertisementBlobUrl(id).then((result) => {
        running -= 1;
        if(disposed || thumbs[id] !== entry){
          if(result.ok) URL.revokeObjectURL(result.data);
        }else if(result.ok){
          entry.url = result.data;
        }else{
          entry.failed = true;
        }
        pump();
      });
    }
  }
  function sync(list){
    const alive = new Set(list.map((ad) => String(ad.id)));
    Object.keys(thumbs).filter((id) => !alive.has(id)).forEach(drop);
    for(const ad of list){
      if(ad.media_type !== 'image'){
        drop(ad.id);
        continue;
      }
      const current = thumbs[ad.id];
      // 上次失敗的，重新整理時再試一次。
      if(current && current.key === keyOf(ad) && !current.failed) continue;
      drop(ad.id);
      const entry = reactive({ key: keyOf(ad), url: '', failed: false });
      thumbs[ad.id] = entry;
      queue.push({ id: ad.id, entry });
    }
    pump();
  }
  watch(items, sync);
  onBeforeUnmount(() => {
    disposed = true;
    Object.keys(thumbs).forEach(drop);
  });

  return { thumbs, dropThumb: drop };
}
