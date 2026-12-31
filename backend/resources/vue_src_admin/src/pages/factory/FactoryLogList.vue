<template>
  <div class="factory-logs">
    <section class="ds__card">
      <div class="ds__toolbar">
        <el-input v-model="filters.app_id" class="factory-logs__filter" placeholder="app_id" clearable @keyup.enter="search" @clear="search" />
        <el-input v-model="filters.module" class="factory-logs__filter" placeholder="模組，如 guest" clearable @keyup.enter="search" @clear="search" />
        <el-input v-model="filters.action" class="factory-logs__filter" placeholder="方法名稱" title="例如 FactoryGuestApplyController@index" clearable @keyup.enter="search" @clear="search" />
        <el-select v-model="filters.type" class="factory-logs__option" placeholder="全部類型" clearable @change="search">
          <el-option v-for="(label, value) in typeLabels" :key="value" :label="label" :value="value" />
        </el-select>
        <el-select v-model="filters.success" class="factory-logs__option" placeholder="全部結果" clearable @change="search">
          <el-option label="成功" :value="1" />
          <el-option label="失敗" :value="0" />
        </el-select>
        <el-date-picker
          v-model="range"
          class="factory-logs__range"
          type="datetimerange"
          value-format="YYYY-MM-DD HH:mm:ss"
          :default-time="[new Date(2000, 0, 1, 0, 0, 0), new Date(2000, 0, 1, 23, 59, 59)]"
          start-placeholder="開始時間"
          end-placeholder="結束時間"
          @change="search"
        />
        <div class="ds__actions">
          <el-button @click="reset">清除條件</el-button>
          <el-button type="primary" :loading="loading" @click="search">
            <i v-if="!loading" class="fa-solid fa-magnifying-glass ds__icon" aria-hidden="true"></i>查詢
          </el-button>
        </div>
      </div>

      <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="load" />

      <el-table v-loading="loading" :data="logs" empty-text="沒有符合條件的記錄" :row-class-name="rowClass" @row-click="handleRowClick">
        <el-table-column label="時間" width="170">
          <!-- 整列都能點開詳細資料；時間做成按鈕，只用鍵盤的人也能打開。 -->
          <template #default="{ row }">
            <button v-if="hasDetail(row)" type="button" class="ds__rowname" :aria-label="`檢視 ${row.created_at} 的詳細資料`" @click.stop="openDetail(row)">{{ row.created_at }}</button>
            <span v-else>{{ row.created_at }}</span>
          </template>
        </el-table-column>
        <el-table-column label="app_id／來源 IP" min-width="180">
          <template #default="{ row }">
            <p class="factory-logs__line">{{ row.app_id }}</p>
            <p class="factory-logs__sub">{{ row.ip || '—' }}</p>
          </template>
        </el-table-column>
        <el-table-column label="類型" min-width="110">
          <template #default="{ row }">
            <p class="factory-logs__line">{{ typeLabels[row.type] || row.type }}</p>
            <p v-if="row.reason" class="factory-logs__sub">{{ reasonLabels[row.reason] || row.reason }}</p>
          </template>
        </el-table-column>
        <el-table-column label="請求／處理方法" min-width="260">
          <template #default="{ row }">
            <p class="factory-logs__line"><span v-if="row.method" class="factory-logs__method">{{ row.method }}</span>{{ row.path || '—' }}</p>
            <p class="factory-logs__sub">{{ [row.module, row.action].filter(Boolean).join('｜') || '—' }}</p>
          </template>
        </el-table-column>
        <el-table-column label="結果／耗時" width="120">
          <template #default="{ row }">
            <el-tag :type="row.success ? 'success' : 'danger'">{{ row.success ? '成功' : '失敗' }}</el-tag>
            <span v-if="row.status_code" class="factory-logs__code">{{ row.status_code }}</span>
            <p class="factory-logs__sub">{{ row.duration_ms === null || row.duration_ms === undefined ? '—' : `${row.duration_ms} ms` }}</p>
          </template>
        </el-table-column>
      </el-table>

      <div v-if="total > perPage" class="ds__pager">
        <span>共 {{ total }} 筆</span>
        <el-pagination v-model:current-page="page" layout="prev, pager, next" :page-size="perPage" :total="total" @current-change="load" />
      </div>
    </section>

    <el-dialog v-model="detailVisible" title="API 呼叫詳細資料" width="900px">
      <div v-loading="detailLoading">
        <el-alert v-if="detailError" :title="detailError" type="error" :closable="false" />
        <template v-if="detail">
          <el-descriptions :column="2" border size="small">
            <el-descriptions-item label="app_id">{{ detail.app_id }}</el-descriptions-item>
            <el-descriptions-item label="結果">
              <el-tag :type="detail.success ? 'success' : 'danger'" size="small">{{ detail.success ? '成功' : '失敗' }}</el-tag>
              狀態碼 {{ detail.status_code }}
            </el-descriptions-item>
            <el-descriptions-item label="請求起始時間">{{ detail.started_at || '—' }}</el-descriptions-item>
            <el-descriptions-item label="處理耗時">{{ detail.duration_ms ?? '—' }} ms</el-descriptions-item>
            <el-descriptions-item label="記錄寫入時間">{{ detail.created_at }}</el-descriptions-item>
            <el-descriptions-item label="來源 IP">{{ detail.ip }}</el-descriptions-item>
            <el-descriptions-item label="業務模組">{{ detail.module || '—' }}</el-descriptions-item>
            <el-descriptions-item label="具體方法">{{ detail.action || '—' }}</el-descriptions-item>
            <el-descriptions-item label="請求">{{ detail.method }} {{ detail.path }}</el-descriptions-item>
            <el-descriptions-item label="路由樣式">{{ detail.route || '—' }}</el-descriptions-item>
            <el-descriptions-item label="所需 scope">{{ detail.scope || '—' }}</el-descriptions-item>
            <el-descriptions-item label="記錄原因">{{ detail.reason === 'debug' ? '除錯模式' : '非 2xx 回應' }}</el-descriptions-item>
          </el-descriptions>

          <h3 class="factory-logs__h2">請求</h3>
          <template v-for="sec in requestSections" :key="sec.title">
            <h4 class="factory-logs__h">{{ sec.title }}</h4>
            <pre class="factory-logs__pre">{{ sec.text }}</pre>
          </template>
          <p v-if="!requestSections.length" class="factory-logs__hint">（無請求資訊）</p>

          <h3 class="factory-logs__h2">回應</h3>
          <h4 class="factory-logs__h">回應 Header</h4>
          <pre class="factory-logs__pre">{{ pretty(detail.response_headers) }}</pre>
          <h4 class="factory-logs__h">回應內容（{{ detail.response_size ?? 0 }} bytes）</h4>
          <pre class="factory-logs__pre factory-logs__pre--tall">{{ pretty(detail.response_data) }}</pre>

          <p class="factory-logs__hint">敏感值（password、secret、token、authorization、cookie 等）已遮罩為 ***；每個區塊過長會被截斷並標註。記錄保留 30 天後自動移除。</p>
        </template>
      </div>
    </el-dialog>
  </div>
</template>

<script setup>
/* *****************************************
File: FactoryLogList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-19
Description: App 記錄搜尋（依 app_id、業務模組、具體方法、結果、時間）與 API 呼叫詳細資料（傳入參數、完整回應）。
***************************************** */

import { computed, onMounted, reactive, ref } from 'vue';
import { fetchLogDetail, fetchLogs } from '../../api/factory';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';

const typeLabels = { token: '簽發 token', scope_denied: '權限被拒', call: 'API 呼叫', admin: '後臺操作' };
const reasonLabels = { non_2xx: '非 2xx 回應', debug: '除錯模式' };

const logs = ref([]);
const loading = ref(false);
const loadError = ref('');
const page = ref(1);
const perPage = 20;
const total = ref(0);
const range = ref(null);
const filters = reactive({ app_id: '', module: '', action: '', type: '', success: '' });

function search() {
  page.value = 1;
  load();
}

function reset() {
  Object.assign(filters, { app_id: '', module: '', action: '', type: '', success: '' });
  range.value = null;
  search();
}

async function load() {
  loading.value = true;
  loadError.value = '';

  const r = await fetchLogs({
    ...filters,
    date_from: range.value?.[0] ?? '',
    date_to: range.value?.[1] ?? '',
    page: page.value,
    per_page: perPage,
  });

  loading.value = false;

  if (!r.ok) {
    loadError.value = r.message;

    return;
  }

  logs.value = r.data.items;
  total.value = r.data.total;
}

// ── 詳細資料：傳入參數與完整回應 ─────────────────
const detailVisible = ref(false);
const detailLoading = ref(false);
const detailError = ref('');
const detail = ref(null);

// 只有「API 呼叫」有詳細資料(傳入參數與回應)，其他類型點了沒有反應。
const hasDetail = (row) => row.type === 'call';
const rowClass = ({ row }) => (hasDetail(row) ? 'factory-logs__row--open is-row-clickable' : '');

function handleRowClick(row) {
  // 拖曳選取文字(例如要複製 app_id)時不開。
  if (!hasDetail(row) || window.getSelection()?.toString()) return;
  openDetail(row);
}

async function openDetail(row) {
  detail.value = null;
  detailError.value = '';
  detailVisible.value = true;
  detailLoading.value = true;

  const r = await fetchLogDetail(row.id);

  detailLoading.value = false;

  if (!r.ok) {
    detailError.value = r.message;

    return;
  }

  detail.value = r.data;
}

// 請求資訊（JSON 字串）依區塊分段顯示，空的區塊不顯示
const requestSections = computed(() => {
  if (!detail.value?.request_data) {
    return [];
  }

  let req;

  try {
    req = JSON.parse(detail.value.request_data);
  } catch {
    return [{ title: '請求資訊（無法解析，顯示原文）', text: detail.value.request_data }];
  }

  const blocks = [
    ['完整 URL', req.url],
    ['用戶端（IP、User-Agent、Referer…）', req.client],
    ['路由參數', req.route_params],
    ['GET 參數（query）', req.query],
    ['POST 表單（form）', req.form],
    ['JSON body', req.json],
    ['上傳檔案（只記檔名／大小／類型）', req.files],
    ['原始 body', req.raw_body],
    ['請求 Header', req.headers],
  ];

  return blocks
    .filter(([, v]) => v !== null && v !== undefined && v !== '' && !(typeof v === 'object' && Object.keys(v).length === 0))
    .map(([title, v]) => ({ title, text: typeof v === 'string' ? v : JSON.stringify(v, null, 2) }));
});

// 內容是 JSON 字串就排版；被截斷而不是合法 JSON 時照原樣顯示
function pretty(text) {
  if (!text) {
    return '（無）';
  }

  try {
    return JSON.stringify(JSON.parse(text), null, 2);
  } catch {
    return text;
  }
}

onMounted(load);
</script>

<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
.factory-logs__method {
  display: inline-block;
  min-width: 48px;
  margin-right: 6px;
  font-weight: 600;
  color: var(--el-color-primary);
}

.factory-logs__code {
  margin-left: 6px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.factory-logs__h2 {
  margin: 22px 0 4px;
  padding-bottom: 4px;
  border-bottom: 1px solid var(--el-border-color);
}

.factory-logs__pre--tall {
  max-height: 420px;
}

.factory-logs__h {
  margin: 16px 0 6px;
}

.factory-logs__pre {
  max-height: 260px;
  overflow: auto;
  padding: 10px 12px;
  background: var(--el-fill-color-light);
  border-radius: 4px;
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-all;
}

.factory-logs__hint {
  margin-top: 8px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

:deep(.factory-logs__row--open) {
  cursor: pointer;
}

:deep(.factory-logs__row--open:hover) .ds__rowname {
  color: var(--el-color-primary);
}

.factory-logs__filter {
  width: 180px;
}

.factory-logs__option {
  width: 130px;
}

.factory-logs__range.el-date-editor {
  flex: 0 1 360px;
}

.factory-logs__line,
.factory-logs__sub {
  margin: 0;
  line-height: 1.5;
  word-break: break-all;
}

.factory-logs__sub {
  font-size: 12px;
  color: #6b7280;
}
</style>
