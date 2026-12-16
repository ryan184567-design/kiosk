<script setup>
// 連線狀態提示（src/composables/useConnectivity.js）：
//   'local'   訪客機服務中斷：蓋住整個訪客畫面，暫停所有作業（畫面無法呼叫任何 API）
//   'backend' 連不到後端：進入離線模式，只在畫面上方顯示提示條，不擋操作；
//             報到、無預約登記、離場改由本機服務以預先下載的當日資料處理，連線恢復後自動同步（server/offlineData.js）
// 連線恢復後自動消失，訪客可繼續原本的步驟；長時間未操作仍會由閒置重置回到首頁
// 暫存筆數、離線資料等明細只在櫃台螢幕顯示（StaffView「離線資料」視窗），不給訪客看
import { ref } from 'vue'
import { CloudSyncOutlined, DisconnectOutlined, ReloadOutlined } from '@ant-design/icons-vue'
import { offlineReason } from '@/composables/useConnectivity'

const checking = ref(false)

const recheck = async () => {
  if (checking.value) return
  checking.value = true
  try {
    // 本機服務中斷時只能等 socket 自動重連，重新整理頁面也打不開
    await new Promise((r) => setTimeout(r, 1500))
  } finally {
    checking.value = false
  }
}
</script>

<template>
  <transition name="offline">
    <div v-if="offlineReason === 'backend'" class="offline-bar" role="status" aria-live="polite">
      <CloudSyncOutlined class="offline-bar__icon" />
      <strong>{{ $t('offline.modeTitle') }}</strong>
      <span class="offline-bar__hint">{{ $t('offline.modeHint') }}</span>
    </div>
  </transition>
  <transition name="offline">
    <div v-if="offlineReason === 'local'" class="offline" role="alertdialog" aria-live="assertive">
      <div class="offline__card">
        <div class="offline__icon">
          <DisconnectOutlined />
        </div>
        <h1 class="offline__title">{{ $t('offline.title') }}</h1>
        <p class="offline__hint">{{ $t('offline.hint') }}</p>
        <p class="offline__detail">{{ $t('offline.local') }}</p>
        <a-button size="large" class="offline__btn" :loading="checking" @click="recheck">
          <template #icon><ReloadOutlined /></template>
          {{ checking ? $t('offline.checking') : $t('offline.retry') }}
        </a-button>
      </div>
    </div>
  </transition>
</template>

<style scoped>
.offline {
  position: fixed;
  inset: 0;
  z-index: 1500;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  background: rgba(16, 41, 90, 0.72);
  backdrop-filter: blur(4px);
}
.offline__card {
  width: min(640px, 100%);
  padding: clamp(32px, 5vw, 56px) clamp(24px, 4vw, 48px);
  text-align: center;
  background: var(--card);
  border-radius: 24px;
  box-shadow: var(--shadow);
}
.offline__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 112px;
  height: 112px;
  margin-bottom: 20px;
  font-size: 56px;
  color: #d4380d;
  background: #fff2e8;
  border-radius: 50%;
  animation: offline-pulse 2s ease-in-out infinite;
}
.offline__title {
  margin: 0 0 12px;
  font-size: clamp(30px, 3.6vw, 42px);
  font-weight: 800;
  color: var(--brand-dark);
}
.offline__hint {
  margin: 0;
  font-size: clamp(18px, 1.9vw, 22px);
  line-height: 1.7;
  white-space: pre-line;
  color: var(--text);
}
.offline__detail {
  margin: 12px 0 0;
  font-size: 16px;
  color: var(--muted);
}
.offline__btn {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  min-width: 200px;
  height: 56px;
  margin: 32px auto 0;
  font-size: 20px;
  border-radius: 12px;
}
/* 離線模式提示條：固定在畫面上方中央，不攔截點擊（不影響下方按鈕操作） */
.offline-bar {
  position: fixed;
  top: 12px;
  left: 50%;
  z-index: 900;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 6px 12px;
  max-width: calc(100% - 32px);
  padding: 8px 20px;
  font-size: 16px;
  color: #873800;
  background: #fff7e6;
  border: 1px solid #ffd591;
  border-radius: 999px;
  box-shadow: 0 4px 12px rgba(16, 41, 90, 0.12);
  transform: translateX(-50%);
  pointer-events: none;
  box-sizing: border-box;
}
.offline-bar__icon {
  font-size: 20px;
  color: #d46b08;
}
.offline-bar__hint {
  color: #ad4e00;
}
@keyframes offline-pulse {
  0%,
  100% {
    transform: scale(1);
  }
  50% {
    transform: scale(1.06);
  }
}
.offline-enter-active,
.offline-leave-active {
  transition: opacity 0.25s;
}
.offline-enter-from,
.offline-leave-to {
  opacity: 0;
}
</style>
