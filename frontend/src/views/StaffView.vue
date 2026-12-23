<script setup>
// 櫃台螢幕（/staff）：即時顯示訪客進度與證件存放格位、取消 / 重置本次報到
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Modal, message } from 'ant-design-vue'
import {
  CheckCircleFilled,
  CheckOutlined,
  ClockCircleOutlined,
  DesktopOutlined,
  IdcardOutlined,
  InboxOutlined,
  SettingOutlined,
  StopOutlined,
  WifiOutlined,
  ApiOutlined,
  CloudSyncOutlined,
  CloudDownloadOutlined,
} from '@ant-design/icons-vue'
import BrandLogo from '@/components/BrandLogo.vue'
import SettingsDrawer from '@/components/SettingsDrawer.vue'
import OfflineDataModal from '@/components/OfflineDataModal.vue'
import { emit, on, realtime } from '@/realtime/socket'
import { useClock } from '@/composables/useClock'
import { debug } from '@/utils/logger'
import { formatPassCode } from '@/stores/visit'

const clock = useClock()
const settingsOpen = ref(false)
const offlineDataOpen = ref(false) // 離線資料明細視窗

// 證件掃描器狀態（伺服器 scanner:status）
const scannerTag = computed(() => {
  const s = realtime.scanner
  if (!s) return { color: 'default', text: '—' }
  if (s.type === 'mock') return { color: 'blue', text: '模擬' }
  if (s.scanning) return { color: 'processing', text: '掃描中' }
  if (s.connected && s.ready) return { color: 'green', text: s.armed ? '等待證件' : '就緒' }
  if (!s.connected) return { color: 'red', text: '未連線' }
  const reason = { OCCUPIED: '被其他程式佔用', NO_DEVICE: '未偵測到掃描器', NO_SOURCE: '無法判斷掃描來源' }[s.errorCode]
  return { color: 'red', text: reason || '未就緒' }
})

// 後端連線狀態與離線暫存（伺服器 network:status，見 server/network.js、server/offlineQueue.js）
const backendTag = computed(() => {
  const n = realtime.network
  if (!realtime.connected || !n) return { color: 'default', text: '—', title: '' }
  if (!n.configured) return { color: 'orange', text: '未設定', title: '尚未設定後端網址（系統設定 → 後端 API）' }
  if (!n.online) return { color: 'red', text: '中斷（離線模式）', title: n.lastError || '' }
  return { color: 'green', text: '正常', title: '' }
})
// 離線資料（server/offlineData.js）：狀態列只顯示狀態與更新時間（現場螢幕小），明細點擊後在視窗查看
const offlineDataTag = computed(() => {
  const d = realtime.network?.offlineData
  if (!d || !realtime.network?.configured) return null
  const at = d.appliesAt ? new Date(d.appliesAt).toLocaleTimeString('zh-TW', { hour12: false, hour: '2-digit', minute: '2-digit' }) : ''
  const missing = d.floorsWithoutCard || []
  // 狀態：尚未下載 / 下載失敗 / 缺樓層卡（離線時部分樓層無法報到）/ 正常
  const state = !at ? '尚未下載' : d.lastError ? '下載失敗' : missing.length ? '缺樓層卡' : ''
  return {
    color: !at || d.lastError ? 'red' : missing.length ? 'orange' : 'default',
    text: at ? `${at} 更新${state ? `（${state}）` : ''}` : state,
    title: [
      at && `當日預約 ${d.applies} 筆、樓層卡 ${d.cards} 張${d.offlineCheckedIn ? `、離線報到 ${d.offlineCheckedIn} 筆` : ''}`,
      d.cardsAt && `離線樓層卡前綴：${d.cardPrefix || '未設定（以樓層為編號）'}（系統設定 → 後端 API → 離線特殊卡前綴）`,
      missing.length && `以下樓層沒有離線樓層卡，離線時無法報到：${missing.join('、')}`,
      d.offlineCheckedIn && '離線報到的訪客（樓層卡）與網路中斷期間的離場，請至後台手動辦理離場',
      d.lastError && `最近下載錯誤：${d.lastError}`,
    ]
      .filter(Boolean)
      .join('\n'),
  }
})
const queueTag = computed(() => {
  const q = realtime.network?.queue
  if (!q || (!q.pending && !q.failed)) return null
  const parts = []
  if (q.pending) parts.push(`待同步 ${q.pending} 筆`)
  if (q.failed) parts.push(`同步失敗 ${q.failed} 筆`)
  return {
    color: q.failed ? 'red' : 'orange',
    text: parts.join('、'),
    title: q.failed ? '被後端拒絕的資料存於 data/offline-failed.json，請人工處理' : q.lastError || '',
  }
})

// ── 訪客狀態（由訪客螢幕同步） ──
const session = ref(null) // { route, routeName, visit, updatedAt }
const visit = computed(() => session.value?.visit || null)
const routeName = computed(() => session.value?.routeName || 'home')

const APPOINTMENT_STEPS = [
  { name: 'appointment-scan', title: '掃描 / 輸入' },
  { name: 'appointment-verifying', title: '驗證預約' },
  { name: 'appointment-verified', title: '驗證成功' },
  { name: 'identity', title: '身份驗證' },
  { name: 'locker', title: '證件存放' },
  { name: 'agreement', title: '簽署協議' },
  { name: 'printing', title: '列印訪客證' },
  { name: 'notified', title: '完成' },
]
const WALKIN_STEPS = [
  { name: 'walk-in-floor', title: '選擇樓層' },
  { name: 'walk-in-company', title: '選擇公司' },
  { name: 'walk-in-form', title: '填寫資料' },
  { name: 'walk-in-done', title: '已通知受訪公司' },
]
const PURPOSES = {
  business: '業務洽談',
  meeting: '會議',
  interview: '面試',
  delivery: '送貨 / 收件',
  maintenance: '維修 / 施工',
  other: '其他',
}

const steps = computed(() => (visit.value?.mode === 'walkIn' ? WALKIN_STEPS : APPOINTMENT_STEPS))
const currentStep = computed(() => {
  const i = steps.value.findIndex((s) => s.name === routeName.value)
  // 最後一步視為已完成
  return i === steps.value.length - 1 ? steps.value.length : i
})
const isActive = computed(() => !!visit.value?.mode && routeName.value !== 'home')
const modeText = computed(() =>
  visit.value?.mode === 'appointment' ? '有預約' : visit.value?.mode === 'walkIn' ? '無預約' : '—',
)
const updatedAt = computed(() =>
  session.value?.updatedAt
    ? new Date(session.value.updatedAt).toLocaleTimeString('zh-TW', { hour12: false })
    : '',
)

// ── 證件存放格位（由訪客在訪客螢幕自行選擇，櫃台僅顯示） ──
const choosingLocker = computed(() => routeName.value === 'locker' && !visit.value?.locker)

// ── 取消 / 重置 ──
const resetSession = () => {
  Modal.confirm({
    title: '確定要取消本次報到？',
    content: '訪客螢幕將清除所有資料並返回首頁。',
    okText: '取消報到',
    okType: 'danger',
    cancelText: '返回',
    centered: true,
    onOk: () => {
      debug('Flow', '櫃台：取消 / 重置本次報到')
      emit('session:reset')
      message.info('已重置訪客螢幕')
    },
  })
}

// ── socket ──
const offs = []
onMounted(() => {
  offs.push(
    on('session:update', (s) => {
      session.value = s
    }),
  )
})
onBeforeUnmount(() => offs.forEach((off) => off()))
</script>

<template>
  <div class="staff">
    <header class="staff__header">
      <div class="staff__brand">
        <BrandLogo />
        <span class="staff__title">櫃台作業</span>
      </div>
      <div class="staff__status">
        <a-tag :color="realtime.connected ? 'green' : 'red'">
          <WifiOutlined /> 伺服器：{{ realtime.connected ? '已連線' : '未連線' }}
        </a-tag>
        <a-tag :color="realtime.presence.visitor ? 'green' : 'orange'">
          <DesktopOutlined /> 訪客螢幕：{{ realtime.presence.visitor ? '在線' : '離線' }}
        </a-tag>
        <a-tag :color="backendTag.color" :title="backendTag.title">
          <ApiOutlined /> 後端：{{ backendTag.text }}
        </a-tag>
        <a-tag v-if="queueTag" :color="queueTag.color" :title="queueTag.title" class="clickable" @click="offlineDataOpen = true">
          <CloudSyncOutlined /> 離線暫存：{{ queueTag.text }}
        </a-tag>
        <a-tag
          v-if="offlineDataTag"
          :color="offlineDataTag.color"
          :title="`${offlineDataTag.title ? `${offlineDataTag.title}\n` : ''}點擊查看明細`"
          class="clickable"
          @click="offlineDataOpen = true"
        >
          <CloudDownloadOutlined /> 離線資料：{{ offlineDataTag.text }}
        </a-tag>
        <a-tag :color="scannerTag.color" :title="realtime.scanner?.error || realtime.scanner?.device || ''">
          <IdcardOutlined /> 掃描器：{{ scannerTag.text }}
        </a-tag>
        <a-button class="staff__settings" @click="settingsOpen = true"><SettingOutlined /> 系統設定</a-button>
        <time class="staff__clock">{{ clock }}</time>
      </div>
    </header>

    <SettingsDrawer v-model:open="settingsOpen" />
    <OfflineDataModal v-model:open="offlineDataOpen" />

    <main class="staff__body">
      <!-- 訪客進度 -->
      <section class="card panel">
        <div class="card__head">
          <h2>訪客進度</h2>
          <span v-if="updatedAt" class="card__time"><ClockCircleOutlined /> 更新於 {{ updatedAt }}</span>
        </div>

        <a-empty v-if="!isActive" description="等待訪客操作" class="card__empty" />

        <template v-else>
          <ol class="progress">
            <li
              v-for="(s, i) in steps"
              :key="s.name"
              class="progress__item"
              :class="{ 'is-done': i < currentStep, 'is-current': i === currentStep }"
            >
              <span class="progress__no">
                <CheckOutlined v-if="i < currentStep" />
                <template v-else>{{ i + 1 }}</template>
              </span>
              {{ s.title }}
            </li>
          </ol>

          <a-descriptions bordered size="middle" :column="2" class="info">
            <a-descriptions-item label="到訪方式">{{ modeText }}</a-descriptions-item>
            <a-descriptions-item label="目前步驟">
              {{ steps.find((s) => s.name === routeName)?.title || routeName }}
            </a-descriptions-item>

            <!-- 有預約 -->
            <template v-if="visit.mode === 'appointment'">
              <a-descriptions-item label="訪客姓名">{{ visit.visitor?.name || '—' }}</a-descriptions-item>
              <a-descriptions-item label="手機號碼">
                {{ visit.visitor?.phone || '—' }}
              </a-descriptions-item>
              <a-descriptions-item label="訪客公司">{{ visit.visitor?.company || '—' }}</a-descriptions-item>
              <a-descriptions-item label="受訪人">
                {{ visit.visitor ? `${visit.visitor.hostDept || ''} ${visit.visitor.hostName || ''}` : '—' }}
              </a-descriptions-item>
              <a-descriptions-item label="速通碼">
                <template v-if="visit.passCode">
                  {{ formatPassCode(visit.passCode, visit.passCode.length) }}
                  <a-tag :color="visit.passCodeSource === 'scan' ? 'green' : 'blue'">
                    {{ visit.passCodeSource === 'scan' ? '掃描 QR Code' : '手動輸入' }}
                  </a-tag>
                </template>
                <template v-else>—</template>
              </a-descriptions-item>
              <a-descriptions-item label="證件資料">
                <template v-if="visit.identity?.idCard">
                  {{ visit.identity.idCard.name }}／{{ visit.identity.idCard.idNumber }}
                  <a-tag v-if="visit.identity.idCard.docType === 'passport'" color="purple">護照</a-tag>
                  <a-tag v-else-if="visit.identity.idCard.docType === 'insurance'" color="cyan">健保卡</a-tag>
                  <a-tag v-if="visit.identity.idCard.manual" color="blue">手動輸入</a-tag>
                </template>
                <template v-else>—</template>
              </a-descriptions-item>
              <a-descriptions-item label="存放格位">
                <strong v-if="visit.locker" class="info__locker">{{ visit.locker.label }}</strong>
                <a-tag v-else-if="choosingLocker" color="orange">訪客選擇中</a-tag>
                <template v-else>—</template>
              </a-descriptions-item>
              <a-descriptions-item label="同意條款">
                <CheckCircleFilled v-if="visit.agreed" class="info__ok" />
                <template v-else>—</template>
              </a-descriptions-item>
              <a-descriptions-item label="預約單號">{{ visit.badge?.badgeNo || '—' }}</a-descriptions-item>
              <a-descriptions-item label="卡號">{{ visit.badge?.cardNo || '—' }}</a-descriptions-item>
            </template>

            <!-- 無預約 -->
            <template v-else>
              <a-descriptions-item label="樓層">{{ visit.walkIn?.floor?.label || '—' }}</a-descriptions-item>
              <a-descriptions-item label="受訪公司">{{ visit.walkIn?.company?.name || '—' }}</a-descriptions-item>
              <a-descriptions-item label="訪客姓名">{{ visit.walkIn?.form?.name || '—' }}</a-descriptions-item>
              <a-descriptions-item label="手機號碼">{{ visit.walkIn?.form?.phone || '—' }}</a-descriptions-item>
              <a-descriptions-item label="電子郵件">{{ visit.walkIn?.form?.email || '—' }}</a-descriptions-item>
              <a-descriptions-item label="訪客公司">{{ visit.walkIn?.form?.company || '—' }}</a-descriptions-item>
              <a-descriptions-item label="拜訪事由">
                {{ PURPOSES[visit.walkIn?.form?.purposeKey] || visit.walkIn?.form?.purposeLabel || '—' }}
              </a-descriptions-item>
              <a-descriptions-item label="登記編號">{{ visit.registration?.id || '—' }}</a-descriptions-item>
            </template>
          </a-descriptions>
        </template>

        <div class="card__actions">
          <a-button danger size="large" :disabled="!isActive" @click="resetSession">
            <StopOutlined /> 取消 / 重置本次報到
          </a-button>
        </div>
      </section>

      <!-- 證件存放 -->
      <section class="card panel">
        <div class="card__head">
          <h2><InboxOutlined /> 證件存放</h2>
        </div>

        <div class="locker__idle">
          <template v-if="visit?.locker">
            <div class="locker__done">{{ visit.locker.label }}</div>
            <p>本次訪客證件已存放於 {{ visit.locker.label }}</p>
          </template>
          <template v-else-if="choosingLocker">
            <a-spin size="large" />
            <p>訪客正在訪客螢幕選擇證件存放格位</p>
          </template>
          <p v-else>訪客完成身份驗證後，會在訪客螢幕自行選擇證件存放格位，結果將顯示於此</p>
        </div>
      </section>
    </main>
  </div>
</template>

<style scoped>
.staff {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
}
.staff__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 14px 28px;
  background: #fff;
  border-bottom: 1px solid var(--line);
  box-shadow: 0 4px 12px rgba(21, 84, 192, 0.06);
}
.staff__brand {
  display: flex;
  align-items: center;
  gap: 16px;
  flex-shrink: 0; /* 螢幕窄時不要被狀態列擠成直排 */
}
.staff__title {
  white-space: nowrap;
  padding-left: 16px;
  border-left: 2px solid var(--line);
  font-size: 22px;
  font-weight: 800;
  color: var(--brand-dark);
}
.staff__status .clickable {
  cursor: pointer;
}
/* 狀態列：螢幕窄時換行（靠右），不產生橫向捲軸 */
.staff__status {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  min-width: 0;
}
.staff__status :deep(.ant-tag) {
  margin-inline-end: 0;
  font-size: 14px;
  padding: 4px 10px;
  white-space: nowrap;
}
.staff__settings {
  margin-left: 4px;
}
.staff__clock {
  margin-left: 8px;
  font-size: 17px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
.staff__body {
  flex: 1;
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
  gap: 20px;
  padding: 20px 28px 28px;
}
.card {
  display: flex;
  flex-direction: column;
  gap: 18px;
  padding: 22px 24px;
  min-width: 0;
}
.card__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.card__head h2 {
  margin: 0;
  font-size: 20px;
  font-weight: 800;
  color: var(--brand-dark);
}
.card__time {
  font-size: 13px;
  color: var(--muted);
}
.card__empty {
  margin: 60px 0;
}
.card__actions {
  margin-top: auto;
  display: flex;
  justify-content: flex-end;
}
.progress {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}
.progress__item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px 5px 6px;
  font-size: 14px;
  color: #8a97ab;
  background: #f3f6fb;
  border-radius: 999px;
}
.progress__no {
  width: 22px;
  height: 22px;
  display: grid;
  place-items: center;
  font-size: 12px;
  font-weight: 700;
  color: #8a97ab;
  background: #e3e9f3;
  border-radius: 50%;
}
.progress__item.is-done {
  color: var(--brand-dark);
  background: var(--brand-light);
}
.progress__item.is-done .progress__no {
  color: var(--brand);
  background: #d3e3fb;
}
.progress__item.is-current {
  color: #fff;
  font-weight: 700;
  background: var(--brand);
  box-shadow: 0 4px 12px rgba(21, 84, 192, 0.3);
}
.progress__item.is-current .progress__no {
  color: var(--brand);
  background: #fff;
}
.info :deep(.ant-descriptions-item-label) {
  width: 96px;
  white-space: nowrap;
}
.info__locker {
  font-size: 18px;
  color: var(--brand);
}
.info__ok {
  color: #52c41a;
  font-size: 18px;
}
.locker__idle {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  min-height: 240px;
  color: var(--muted);
  font-size: 16px;
  text-align: center;
}
.locker__done {
  padding: 18px 34px;
  font-size: 40px;
  font-weight: 900;
  color: #fff;
  background: var(--brand-gradient);
  border-radius: 16px;
}
@media (max-width: 1000px) {
  .staff__body {
    grid-template-columns: 1fr;
  }
}
/* 小螢幕：縮小頁首留白與字級 */
@media (max-width: 1400px) {
  .staff__header {
    padding: 10px 16px;
  }
  .staff__brand {
    gap: 10px;
  }
  .staff__title {
    padding-left: 10px;
    font-size: 18px;
  }
  .staff__status :deep(.ant-tag) {
    font-size: 13px;
    padding: 2px 8px;
  }
  .staff__clock {
    font-size: 15px;
  }
  .staff__body {
    padding: 16px;
    gap: 16px;
  }
}
</style>
