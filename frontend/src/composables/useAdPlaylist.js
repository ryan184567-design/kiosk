// 廣告播放清單（單例）：從本機服務取得已下載到本機的廣告（/api/ads/playlist，見 server/ads.js）
// 素材網址為本機的 /ads-media/*，斷網時仍可播放；後端清單更新時本機服務送出 ads:updated，這裡重新取得
import { reactive } from 'vue'
import { on } from '@/realtime/socket'
import { isAdScheduled } from '@/utils/adSchedule'
import { debug, logWarning } from '@/utils/logger'

export const adPlaylist = reactive({
  loaded: false,
  version: null,
  clockOffsetMs: 0, // 後端時間 - 本機時間（相差超過 1 分鐘才有值），判斷播放時段用
  items: [], // [{ id, title, order, mediaType: 'image'|'video', mimeType, duration, schedule, src }]
})

let loading = null
let listening = false

export function loadAdPlaylist() {
  if (loading) return loading
  loading = fetch('/api/ads/playlist', { cache: 'no-store' })
    .then((res) => res.json())
    .then((data) => {
      if (!data?.ok) throw new Error(data?.message || '無法取得廣告清單')
      const items = data.enabled === false ? [] : data.items || []
      if (data.version !== adPlaylist.version || items.length !== adPlaylist.items.length) {
        debug('Ads', `廣告清單：${items.length} 則（version ${data.version || '-'}）`)
      }
      Object.assign(adPlaylist, { loaded: true, version: data.version, clockOffsetMs: data.clockOffsetMs || 0, items })
    })
    .catch((err) => {
      // 本機服務暫時連不上：保留目前清單
      logWarning('Ads', `取得廣告清單失敗：${err?.message}`)
    })
    .finally(() => {
      loading = null
    })
  return loading
}

/** 目前時段可播放的廣告（依 order 排序） */
export function playableAds() {
  const now = Date.now() + (adPlaylist.clockOffsetMs || 0)
  return adPlaylist.items.filter((i) => i.src && isAdScheduled(i.schedule, now))
}

export function useAdPlaylist() {
  if (!listening) {
    listening = true
    on('ads:updated', loadAdPlaylist)
    // socket 重新連線（例如本機服務重啟）後重新取得
    on('connect', loadAdPlaylist)
  }
  if (!adPlaylist.loaded) loadAdPlaylist()
  return { adPlaylist, playableAds, loadAdPlaylist }
}
