// 櫃台 / 訪客螢幕即時同步：socket.io 用戶端（單例）
// 事件說明見 server/realtime.js
import { reactive } from 'vue'
import { io } from 'socket.io-client'
import { debug } from '@/utils/logger'

export const realtime = reactive({
  role: null, // 'visitor' | 'staff'
  connected: false, // 是否已連上伺服器
  presence: { visitor: false, staff: false }, // 兩端螢幕是否在線
  scanner: null, // 證件掃描器狀態 { type, connected, ready, device, armed, scanning, error }
  network: null, // 後端連線狀態 { configured, online, since, lastError, queue: { pending, failed } }（見 server/network.js）
  bootId: null, // 本機服務這次啟動的識別碼
  serverRestarted: false, // 開啟頁面後本機服務曾重新啟動（可能已更新版本），訪客螢幕據此在回到首頁時重新載入
})

let socket = null

/** 建立連線（同一頁面只會建立一次） */
export function connectRealtime(role) {
  if (socket) return socket
  realtime.role = role
  socket = io({ query: { role }, transports: ['websocket', 'polling'] })

  socket.on('connect', () => {
    realtime.connected = true
    debug('Socket', `已連線伺服器（角色：${role}）`)
  })
  socket.on('disconnect', (reason) => {
    realtime.connected = false
    realtime.presence = { visitor: false, staff: false }
    realtime.scanner = null
    debug('Socket', `與伺服器中斷連線：${reason}`)
  })
  socket.on('presence', (p) => {
    realtime.presence = p
    debug('Socket', `在線狀態：訪客螢幕 ${p.visitor ? '在線' : '離線'}、櫃台螢幕 ${p.staff ? '在線' : '離線'}`)
  })
  socket.on('scanner:status', (s) => {
    realtime.scanner = s
  })
  socket.on('network:status', (n) => {
    if (realtime.network?.online !== n?.online) debug('Socket', `後端連線：${n?.online ? '正常' : '中斷'}`, n)
    realtime.network = n
  })
  // 重新連線後 bootId 改變 = 本機服務重新啟動過（例如更新 dist 後重啟）
  //   櫃台螢幕：立即重新載入取得新版畫面
  //   訪客螢幕：標記後由 visitorSync 在回到首頁時重新載入，避免中斷報到
  socket.on('server:hello', ({ bootId } = {}) => {
    if (realtime.bootId && bootId && bootId !== realtime.bootId) {
      debug('Socket', '本機服務已重新啟動')
      if (role === 'staff') return location.reload()
      realtime.serverRestarted = true
    }
    realtime.bootId = bootId || realtime.bootId
  })
  socket.onAny((event, ...args) => {
    if (!['presence', 'scanner:status', 'network:status'].includes(event)) debug('Socket', `← ${event}`, ...args)
  })
  return socket
}

/** 送出事件 */
export function emit(event, data) {
  if (!socket) return
  debug('Socket', `→ ${event}`, data)
  socket.emit(event, data)
}

/** 監聽事件，回傳取消監聽的函式 */
export function on(event, handler) {
  socket?.on(event, handler)
  return () => socket?.off(event, handler)
}
