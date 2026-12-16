// 連線狀態：訪客螢幕據此顯示離線提示（見 src/components/OfflineOverlay.vue）
//
// 離線原因：
//   'local'   瀏覽器與本機服務的 socket 中斷（本機服務停止或重新啟動中）→ 「網路連線中斷」畫面，暫停所有作業
//   'backend' 本機服務連不到後端（server/network.js 偵測，經 socket network:status 送達）
//             → 離線模式，畫面照常操作，由本機服務以預先下載的當日資料處理（server/offlineData.js）
// 後端網址尚未設定時不視為離線（開發 / 安裝階段）。
//
// 狀態轉為離線後等待 GRACE_MS 才顯示，避免開頁時 socket 尚未連上、或短暫斷線就閃出提示；恢復連線則立即隱藏。
import { computed, ref, watch } from 'vue'
import { realtime } from '@/realtime/socket'
import { logError } from '@/utils/logger'

const GRACE_MS = 3000

const rawReason = computed(() => {
  if (!realtime.connected) return 'local'
  const n = realtime.network
  if (n && n.configured && n.online === false) return 'backend'
  return null
})

/** 目前顯示中的離線原因：'local' | 'backend' | null */
export const offlineReason = ref(null)

/** 本機暫存、待同步到後端的筆數 */
export const pendingSync = computed(() => realtime.network?.queue?.pending || 0)

let timer = null
watch(
  rawReason,
  (reason) => {
    clearTimeout(timer)
    if (!reason) {
      offlineReason.value = null
      return
    }
    // 已在離線畫面時，原因改變（例如 backend → local）直接更新
    if (offlineReason.value) offlineReason.value = reason
    else timer = setTimeout(() => (offlineReason.value = rawReason.value), GRACE_MS)
  },
  { immediate: true },
)

/** 請本機服務立即重新檢查後端連線（離線畫面的「重新檢查」按鈕） */
export async function checkConnectivity() {
  try {
    const res = await fetch('/api/network/check', { method: 'POST', cache: 'no-store' })
    const data = await res.json()
    if (data?.ok) realtime.network = { ...data, ok: undefined }
  } catch (err) {
    logError('Network', `重新檢查連線失敗：${err?.message}`)
  }
}
