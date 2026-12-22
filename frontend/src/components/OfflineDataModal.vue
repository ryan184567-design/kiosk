<script setup>
// 櫃台螢幕「離線資料」視窗：離線模式相關的明細（只給櫃台看，訪客畫面只顯示離線模式提示條）
//   - 下載的離線資料（server/offlineData.js）：當日預約單、證件櫃、樓層與公司、離線樓層卡
//   - 離線暫存（server/offlineQueue.js）：待同步 / 同步失敗筆數
//   - 離線報到明細：離場一律由後台手動處理
import { computed, ref } from 'vue'
import { message } from 'ant-design-vue'
import { ReloadOutlined } from '@ant-design/icons-vue'
import { realtime } from '@/realtime/socket'

const open = defineModel('open', { type: Boolean, default: false })

const network = computed(() => realtime.network || {})
const data = computed(() => network.value.offlineData || {})
const queue = computed(() => network.value.queue || {})
const missing = computed(() => data.value.floorsWithoutCard || [])

const fmt = (iso) => {
  if (!iso) return '尚未下載'
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? String(iso) : d.toLocaleString('zh-TW', { hour12: false })
}
/** 後端格式 YYYY-MM-DD HH:mm:ss → HH:mm */
const hm = (s) => (s ? String(s).slice(11, 16) : '')

const cardColumns = [
  { title: '樓層', dataIndex: 'floor', width: 80 },
  { title: '卡號', dataIndex: 'card_number' },
  { title: '訪客卡編號', dataIndex: 'person_id' },
]
const cardRows = computed(() =>
  [...(data.value.cardList || [])].sort((a, b) => String(a.floor).localeCompare(String(b.floor), 'zh-Hant', { numeric: true })),
)

const checkInColumns = [
  { title: '報到', dataIndex: 'at', key: 'at', width: 70 },
  { title: '單號', dataIndex: 'reservation_id', key: 'reservation_id' },
  { title: '受訪公司', dataIndex: 'company', key: 'company' },
  { title: '訪客', dataIndex: 'guest_name', key: 'guest_name' },
  { title: '人數', dataIndex: 'guest_count', width: 60 },
  { title: '樓層卡', dataIndex: 'card_number', key: 'card_number' },
  { title: '證件櫃', dataIndex: 'slot_name', width: 80 },
]
const checkInRows = computed(() => [...(data.value.checkIns || [])].sort((a, b) => String(b.at).localeCompare(String(a.at))))

const refreshing = ref(false)
/** 重新偵測連線；連線正常時會補送暫存資料並重新下載離線資料 */
const refresh = async () => {
  refreshing.value = true
  try {
    const res = await fetch('/api/network/check', { method: 'POST', cache: 'no-store' })
    const r = await res.json().catch(() => ({}))
    if (r.online) message.success('已連線，正在同步暫存資料並重新下載離線資料')
    else message.warning('目前仍連不到後端，無法下載')
  } catch {
    message.error('無法連線到訪客機服務')
  } finally {
    refreshing.value = false
  }
}
</script>

<template>
  <a-modal v-model:open="open" title="離線資料" :footer="null" width="960px" centered>
    <a-alert
      v-if="network.configured && !network.online"
      type="warning"
      show-icon
      message="目前連不到後端，訪客機為離線模式：以下載的資料報到，連線恢復後自動同步"
      class="block"
    />
    <a-alert v-if="data.lastError" type="error" show-icon :message="`最近下載錯誤：${data.lastError}`" class="block" />

    <a-descriptions title="下載的資料" bordered size="small" :column="2" class="block">
      <template #extra>
        <a-button size="small" :loading="refreshing" @click="refresh"><ReloadOutlined /> 立即更新</a-button>
      </template>
      <a-descriptions-item label="當日預約單">{{ data.applies || 0 }} 筆（{{ fmt(data.appliesAt) }}）</a-descriptions-item>
      <a-descriptions-item label="證件櫃">{{ fmt(data.slotsAt) }}</a-descriptions-item>
      <a-descriptions-item label="樓層與公司">{{ fmt(data.optionsAt) }}</a-descriptions-item>
      <a-descriptions-item label="離線樓層卡">
        {{ data.cards || 0 }} 張（{{ data.cardPrefix ? `前綴 ${data.cardPrefix}` : '無前綴，以樓層為編號' }}，{{ fmt(data.cardsAt) }}）
      </a-descriptions-item>
      <a-descriptions-item label="待同步">
        <a-tag :color="queue.pending ? 'orange' : 'default'">{{ queue.pending || 0 }} 筆</a-tag>
        <span v-if="queue.lastSyncAt" class="muted">最後同步 {{ fmt(queue.lastSyncAt) }}</span>
      </a-descriptions-item>
      <a-descriptions-item label="同步失敗">
        <a-tag :color="queue.failed ? 'red' : 'default'">{{ queue.failed || 0 }} 筆</a-tag>
        <span v-if="queue.failed" class="muted">存於 data/offline-failed.json，請人工處理</span>
      </a-descriptions-item>
    </a-descriptions>

    <h4 class="title">離線樓層卡</h4>
    <a-alert
      v-if="missing.length"
      type="warning"
      show-icon
      :message="`以下樓層沒有離線樓層卡，離線時無法報到：${missing.join('、')}`"
      class="block"
    />
    <a-table
      :columns="cardColumns"
      :data-source="cardRows"
      :row-key="(r) => r.card_number"
      :pagination="false"
      size="small"
      :scroll="{ y: 200 }"
      class="block"
    />

    <h4 class="title">今日離線報到（{{ checkInRows.length }} 筆）</h4>
    <p class="muted">離線報到的訪客持樓層卡（多人共用），離場請至後台手動處理；網路中斷期間訪客機不受理離場。</p>
    <a-table
      :columns="checkInColumns"
      :data-source="checkInRows"
      :row-key="(r) => r.reservation_id"
      :pagination="false"
      size="small"
      :scroll="{ y: 260 }"
      :locale="{ emptyText: '今日沒有離線報到' }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'at'">{{ hm(record.at) }}</template>
        <template v-else-if="column.key === 'reservation_id'">
          {{ record.reservation_id }}
          <a-tag v-if="record.walk_in" color="blue">無預約</a-tag>
        </template>
        <template v-else-if="column.key === 'company'">
          {{ record.company || '—' }}<span v-if="record.floor" class="muted">（{{ record.floor }}F）</span>
        </template>
        <template v-else-if="column.key === 'guest_name'">{{ record.guest_name || '—' }}</template>
      </template>
    </a-table>
    <p v-if="data.walkInsPending?.length" class="muted pending">
      離線新增、尚未完成報到的無預約登記：{{ data.walkInsPending.join('、') }}
    </p>
  </a-modal>
</template>

<style scoped>
.block {
  margin-bottom: 16px;
}
.title {
  margin: 8px 0;
  font-size: 15px;
  font-weight: 700;
}
.muted {
  margin: 0 0 8px;
  color: rgba(0, 0, 0, 0.45);
}
.pending {
  margin-top: 12px;
}
</style>
