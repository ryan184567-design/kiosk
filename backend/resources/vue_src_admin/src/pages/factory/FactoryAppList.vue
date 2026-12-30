<template>
  <div class="factory-apps">
    <section class="ds__card">
      <p class="ds__note">讓訪客機或廠商系統連接本站。每個 App 有自己的帳號（app_id）和金鑰（app_secret），並且只能做授權給它的事。</p>
      <div class="ds__toolbar">
        <el-input v-model="keyword" class="ds__keyword" placeholder="關鍵字：名稱／app_id" clearable @keyup.enter="search" @clear="search">
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <el-select v-model="statusFilter" class="ds__select" placeholder="全部狀態" clearable @change="search">
          <el-option label="啟用" :value="1" />
          <el-option label="停用" :value="0" />
        </el-select>
        <el-button @click="search">查詢</el-button>
        <div class="ds__actions">
          <el-button :loading="loading" @click="load">
            <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <el-button type="primary" @click="openCreate">
            <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增 App
          </el-button>
        </div>
      </div>

      <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="load" />

      <div v-loading="loading" class="factory-apps__list">
        <el-empty v-if="!loading && !apps.length" description="沒有符合條件的 App" />

        <article v-for="row in apps" :key="row.id" class="app-card" :class="{ 'app-card--off': !row.status }">
          <header class="app-card__head">
            <span class="app-card__icon"><LineIcon name="screen-check" /></span>
            <div class="app-card__title">
              <h3 class="app-card__name">
                {{ row.name }}
                <el-tag :type="stateOf(row).type" effect="light" round>{{ stateOf(row).text }}</el-tag>
                <el-tag v-if="row.is_debug" type="warning" effect="light" round>除錯中</el-tag>
              </h3>
              <p class="app-card__id">
                app_id：{{ row.app_id }}
                <button type="button" class="app-card__copy" :aria-label="`複製 ${row.name} 的 app_id`" title="複製 app_id" @click="copyText(row.app_id)"><LineIcon name="copy" /></button>
              </p>
              <p v-if="row.remark" class="app-card__remark">{{ row.remark }}</p>
            </div>
            <div class="app-card__ops">
              <el-button type="primary" plain @click="openScopes(row)">設定權限</el-button>
              <el-button @click="openEdit(row)">編輯</el-button>
              <el-dropdown trigger="click" @command="(command) => runCommand(command, row)">
                <el-button :aria-label="`${row.name} 的更多操作`">更多<LineIcon name="chevron-down" class="app-card__arrow" /></el-button>
                <template #dropdown>
                  <el-dropdown-menu>
                    <el-dropdown-item command="toggle">{{ row.status ? '停用' : '啟用' }}</el-dropdown-item>
                    <el-dropdown-item command="reset">重設金鑰</el-dropdown-item>
                    <el-dropdown-item command="delete" divided><span class="factory-apps__danger">刪除</span></el-dropdown-item>
                  </el-dropdown-menu>
                </template>
              </el-dropdown>
            </div>
          </header>

          <div class="app-card__body">
            <section class="app-card__scopes">
              <h4 class="app-card__label">可以做的事</h4>
              <p v-if="!row.scopes.length" class="app-card__warn">尚未授權，這個 App 目前什麼都不能做。</p>
              <p v-else-if="describeScopes(row.scopes).all" class="app-card__warn app-card__warn--danger">全部權限：現有和日後新增的功能都能使用。</p>
              <dl v-else class="app-card__groups">
                <template v-for="group in describeScopes(row.scopes).groups" :key="group.module">
                  <dt>{{ group.label }}</dt>
                  <dd>{{ group.everything ? '全部功能（含日後新增）' : group.actions.join('、') }}</dd>
                </template>
              </dl>
            </section>
            <dl class="app-card__facts">
              <dt>最近連線</dt>
              <dd>{{ lastSeen(row.last_used_at) }}</dd>
              <dt>使用期限</dt>
              <dd>{{ row.expired_at ? `${row.expired_at.slice(0, 16)} 到期` : '不過期' }}</dd>
              <dt>允許的來源 IP</dt>
              <dd v-if="row.allowed_ips.length">{{ row.allowed_ips.join('、') }}</dd>
              <dd v-else>不限制<span class="app-card__suggest">建議設定</span></dd>
            </dl>
          </div>
        </article>
      </div>

      <div v-if="total > perPage" class="ds__pager">
        <span>共 {{ total }} 個</span>
        <el-pagination v-model:current-page="page" layout="prev, pager, next" :page-size="perPage" :total="total" @current-change="load" />
      </div>
    </section>

    <!-- 新增／編輯 -->
    <el-dialog v-model="formVisible" :before-close="confirmClose" :title="editing ? '編輯 App' : '新增 App'" width="520px">
      <el-form label-width="110px">
        <el-form-item label="名稱">
          <el-input v-model="form.name" placeholder="例如 自助訪客機 1 號" />
        </el-form-item>
        <el-form-item label="允許的來源 IP">
          <el-input v-model="form.allowed_ips_text" type="textarea" :rows="3" placeholder="每行一個 IP 或 CIDR，留空代表不限制（建議設定）" />
        </el-form-item>
        <el-form-item label="使用期限">
          <el-date-picker v-model="form.expired_at" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="留空代表不過期" />
        </el-form-item>
        <el-form-item label="備註">
          <el-input v-model="form.remark" />
        </el-form-item>
        <el-form-item label="除錯模式">
          <el-switch v-model="form.is_debug" />
          <div class="factory-apps__tip">
            關閉：只記錄回應非 2xx（失敗）的呼叫。<br />
            開啟：成功失敗都記錄，包含傳入參數與完整回應；資料量大，除錯完請關閉。
          </div>
        </el-form-item>
      </el-form>
      <el-alert v-if="formError" :title="formError" type="error" :closable="false" />
      <template #footer>
        <el-button @click="formVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSave">儲存</el-button>
      </template>
    </el-dialog>

    <!-- app_secret 只顯示一次 -->
    <el-dialog v-model="keyVisible" title="請立即儲存金鑰" width="560px" :close-on-click-modal="false" :close-on-press-escape="false" :show-close="false">
      <el-alert type="warning" :closable="false" title="金鑰（app_secret）只會顯示這一次，關閉後無法再檢視，遺失只能重設。" style="margin-bottom: 16px" />
      <el-descriptions :column="1" border>
        <el-descriptions-item label="app_id">{{ issued.app_id }}</el-descriptions-item>
        <el-descriptions-item label="app_secret"><code>{{ issued.app_secret }}</code></el-descriptions-item>
      </el-descriptions>
      <template #footer>
        <el-button @click="copyText(issued.app_secret)">複製金鑰</el-button>
        <el-checkbox v-model="keySaved" style="margin: 0 12px">我已儲存</el-checkbox>
        <el-button type="primary" :disabled="!keySaved" @click="closeKey">關閉</el-button>
      </template>
    </el-dialog>

    <!-- 授權 -->
    <el-dialog v-model="scopeVisible" :before-close="confirmCloseScope" :title="`設定權限：${activeApp?.name || ''}`" width="640px">
      <p class="ds__note">勾選這個 App 可以做的事。勾「全部功能」代表整個模組，日後新增的功能也會自動包含。儲存後最多 60 秒生效。</p>
      <div v-loading="scopeLoading">
        <el-empty v-if="!scopeGroups.length && !scopeLoading" description="尚無已登記的權限，請先執行 php artisan factory:sync-scopes" />
        <section v-for="g in scopeGroups" :key="g.module" class="factory-apps__group">
          <div class="factory-apps__group-head">
            <h4>{{ moduleLabel(g.module) }}</h4>
            <el-checkbox :model-value="selected.has(`${g.module}.*`)" :disabled="selected.has('*')" @change="(v) => toggle(`${g.module}.*`, v)">全部功能</el-checkbox>
          </div>
          <div class="factory-apps__scopes">
            <el-checkbox
              v-for="s in g.scopes"
              :key="s.code"
              :model-value="covered(s.code)"
              :disabled="selected.has('*') || selected.has(`${g.module}.*`)"
              :title="s.code"
              @change="(v) => toggle(s.code, v)"
            >
              {{ scopeLabel(s.code, s.name) }}
            </el-checkbox>
          </div>
        </section>
        <div class="factory-apps__all">
          <el-checkbox :model-value="selected.has('*')" @change="toggleAll">
            <strong class="factory-apps__danger">全部權限</strong>
          </el-checkbox>
          <span class="factory-apps__muted">所有模組現有和日後新增的功能，僅限特殊情況。</span>
        </div>
      </div>
      <el-alert v-if="scopeError" :title="scopeError" type="error" :closable="false" class="ds__notice" />
      <template #footer>
        <el-button @click="scopeVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSaveScopes">儲存權限</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
/* *****************************************
File: FactoryAppList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-19
Description: 廠商 App 管理：列表、新增／編輯、重設 app_secret（只顯示一次）、scope 授權、停用／刪除。
             這頁同時是「後臺管理頁」的樣本：呼叫封裝放 api/factory.js，頁面不直接寫 fetch。
Modified: Callum 2026-12-28 列表改成卡片、權限代碼以中文顯示(見 scopeLabels.js)。
***************************************** */

import { computed, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { createApp, deleteApp, fetchApps, fetchScopes, resetAppKey, setAppScopes, updateApp } from '../../api/factory';
import LineIcon from '../guest/components/LineIcon.vue';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { describeScopes, moduleLabel, scopeLabel } from './scopeLabels';
import { useDiscardGuard } from '../../components/useDiscardGuard';

const apps = ref([]);
const loading = ref(false);
const loadError = ref('');
const keyword = ref('');
const statusFilter = ref('');
const page = ref(1);
const perPage = 10;
const total = ref(0);
const saving = ref(false);

async function load() {
  loading.value = true;
  loadError.value = '';

  const r = await fetchApps({ keyword: keyword.value, status: statusFilter.value, page: page.value, per_page: perPage });

  loading.value = false;

  if (!r.ok) {
    loadError.value = r.message;

    return;
  }

  apps.value = r.data.items;
  total.value = r.data.total;
}

// 換查詢條件要回第一頁，不然停在後面的頁數會查到空清單。
function search() {
  page.value = 1;
  load();
}

// 後端的時間格式是 "YYYY-MM-DD HH:mm:ss"(本地時間)。
const toDate = (text) => new Date(String(text).replace(' ', 'T'));

function stateOf(row) {
  if (!row.status) return { text: '已停用', type: 'info' };
  if (row.expired_at && toDate(row.expired_at) <= new Date()) return { text: '已過期', type: 'danger' };

  return { text: '啟用中', type: 'success' };
}

// last_used_at 是最近一次換取連線憑證的時間。
function lastSeen(text) {
  if (!text) return '尚未連線過';

  return toDate(text).toDateString() === new Date().toDateString() ? `今天 ${text.slice(11, 16)}` : text.slice(0, 16);
}

function runCommand(command, row) {
  if (command === 'toggle') handleToggle(row);
  else if (command === 'reset') handleResetKey(row);
  else if (command === 'delete') handleDelete(row);
}

// ── 新增／編輯 ───────────────────────────────
const formVisible = ref(false);
const editing = ref(null);
const formError = ref('');
const form = reactive({ name: '', allowed_ips_text: '', expired_at: null, remark: '', is_debug: false });

function openCreate() {
  editing.value = null;
  Object.assign(form, { name: '', allowed_ips_text: '', expired_at: null, remark: '', is_debug: false });
  formError.value = '';
  formVisible.value = true;
}

function openEdit(row) {
  editing.value = row;
  Object.assign(form, { name: row.name, allowed_ips_text: row.allowed_ips.join('\n'), expired_at: row.expired_at, remark: row.remark || '', is_debug: !!row.is_debug });
  formError.value = '';
  formVisible.value = true;
}

async function handleSave() {
  formError.value = '';

  // 新開啟除錯模式時提醒：會存傳入參數與完整回應（已遮罩敏感欄位，但仍可能含業務資料）
  if (form.is_debug && !(editing.value && editing.value.is_debug)) {
    try {
      await ElMessageBox.confirm(
        '除錯模式會記錄這個 App 每次呼叫的傳入參數與完整回應（密碼、token 等敏感欄位會遮罩），資料量大且可能包含業務資料。除錯完請記得關閉。確定開啟？',
        '開啟除錯模式',
        { type: 'warning' },
      );
    } catch {
      return;
    }
  }

  saving.value = true;

  const payload = {
    name: form.name,
    allowed_ips: form.allowed_ips_text.split('\n').map((s) => s.trim()).filter(Boolean),
    expired_at: form.expired_at || null,
    remark: form.remark || null,
    is_debug: form.is_debug,
  };

  const r = editing.value
    ? await updateApp(editing.value.id, { ...payload, status: editing.value.status })
    : await createApp(payload);

  saving.value = false;

  if (!r.ok) {
    formError.value = r.message;

    return;
  }

  formVisible.value = false;

  if (!editing.value) {
    showKey(r.data);
  }

  ElMessage.success('已儲存');
  await load();
}

async function handleToggle(row) {
  const next = !row.status;

  try {
    await ElMessageBox.confirm(`確定要${next ? '啟用' : '停用'}「${row.name}」嗎？${next ? '' : '停用後該 App 立即無法使用。'}`, '確認', { type: 'warning' });
  } catch {
    return;
  }

  const r = await updateApp(row.id, {
    name: row.name, status: next, allowed_ips: row.allowed_ips, expired_at: row.expired_at, remark: row.remark,
  });

  if (!r.ok) {
    ElMessage.error(r.message);

    return;
  }

  await load();
}

async function handleDelete(row) {
  try {
    await ElMessageBox.confirm(`確定要刪除「${row.name}」嗎？該 App 會立即失效（歷史記錄保留）。`, '刪除確認', { type: 'warning' });
  } catch {
    return;
  }

  const r = await deleteApp(row.id);

  if (!r.ok) {
    ElMessage.error(r.message);

    return;
  }

  ElMessage.success('已刪除');
  await load();
}

// ── app_secret 只顯示一次 ─────────────────────────
const keyVisible = ref(false);
const keySaved = ref(false);
const issued = reactive({ app_id: '', app_secret: '' });

function showKey(data) {
  Object.assign(issued, { app_id: data.app_id, app_secret: data.app_secret });
  keySaved.value = false;
  keyVisible.value = true;
}

async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
    ElMessage.success('已複製');
  } catch {
    ElMessage.warning('瀏覽器不允許自動複製，請手動選取');
  }
}

function closeKey() {
  keyVisible.value = false;
  issued.app_secret = '';
}

async function handleResetKey(row) {
  try {
    await ElMessageBox.confirm(`重設後舊金鑰立即失效，該機器需更新設定才能繼續使用。確定重設「${row.name}」？`, '重設金鑰', { type: 'warning' });
  } catch {
    return;
  }

  const r = await resetAppKey(row.id);

  if (!r.ok) {
    ElMessage.error(r.message);

    return;
  }

  showKey(r.data);
}

// ── 授權 ─────────────────────────────────────
const scopeVisible = ref(false);
const scopeLoading = ref(false);
const scopeError = ref('');
const scopeGroups = ref([]);
const activeApp = ref(null);
const selected = ref(new Set());

// 已被 `模組.*` 或 `*` 涵蓋的單項，畫面上視為已勾選（但不可取消，需先取消上層）
const covered = computed(() => (code) => selected.value.has(code) || selected.value.has('*') || selected.value.has(`${code.split('.')[0]}.*`));

async function openScopes(row) {
  activeApp.value = row;
  selected.value = new Set(row.scopes);
  scopeError.value = '';
  scopeVisible.value = true;
  scopeLoading.value = true;

  const r = await fetchScopes();

  scopeLoading.value = false;

  if (!r.ok) {
    scopeError.value = r.message;

    return;
  }

  scopeGroups.value = r.data.items;
}

function toggle(code, on) {
  const next = new Set(selected.value);

  if (on) {
    next.add(code);

    // 勾整個模組時，單項授權變成多餘，移除避免混淆
    if (code.endsWith('.*')) {
      [...next].filter((c) => c !== code && c.startsWith(code.slice(0, -1))).forEach((c) => next.delete(c));
    }
  } else {
    next.delete(code);
  }

  selected.value = next;
}

async function toggleAll(on) {
  if (on) {
    try {
      await ElMessageBox.confirm('「全部權限」會讓這個 App 能呼叫所有現有與未來的機器介面，僅限特殊場景。確定要授予？', '高風險授權', { type: 'error' });
    } catch {
      return;
    }

    selected.value = new Set(['*']);

    return;
  }

  selected.value = new Set();
}

async function handleSaveScopes() {
  scopeError.value = '';
  saving.value = true;

  const r = await setAppScopes(activeApp.value.id, [...selected.value]);

  saving.value = false;

  if (!r.ok) {
    scopeError.value = r.message;

    return;
  }

  scopeVisible.value = false;
  ElMessage.success('已儲存權限（最多 60 秒內生效）');
  await load();
}

onMounted(load);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => formVisible.value, () => form, { busy: () => saving.value });
const confirmCloseScope = useDiscardGuard(() => scopeVisible.value, () => [...selected.value].sort(), { loading: () => scopeLoading.value, busy: () => saving.value });
</script>

<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
.factory-apps__list {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-height: 80px;
}

.app-card {
  border: 1px solid #e5e7eb;
  border-radius: 10px;
}

.app-card--off .app-card__body,
.app-card--off .app-card__icon {
  opacity: 0.55;
}

.app-card__head {
  display: flex;
  flex-wrap: wrap;
  gap: 14px;
  align-items: flex-start;
  padding: 16px 20px;
}

.app-card__icon {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  font-size: 17px;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
  border-radius: 10px;
}

.app-card__title {
  flex: 1;
  min-width: 220px;
}

.app-card__name {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin: 0;
  font-size: 17px;
  color: #111827;
}

.app-card__id,
.app-card__remark {
  margin: 4px 0 0;
  font-size: 13px;
  color: #6b7280;
  overflow-wrap: anywhere;
}

.app-card__copy {
  padding: 0 4px;
  color: #6b7280;
  cursor: pointer;
  background: transparent;
  border: 0;
  border-radius: 4px;
  transition: color var(--app-transition-duration) var(--app-transition-timing);
}

.app-card__copy:hover {
  color: var(--el-color-primary);
}

.app-card__ops {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.app-card__ops .el-button + .el-button {
  margin-left: 0;
}

.app-card__arrow {
  margin-left: 4px;
  font-size: 10px;
}

.app-card__body {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  border-top: 1px solid #f0f0f0;
}

.app-card__scopes {
  padding: 14px 20px 16px;
}

.app-card__label {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #6b7280;
}

.app-card__groups,
.app-card__facts {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: 8px 16px;
  margin: 0;
  font-size: 14px;
  line-height: 1.6;
}

.app-card__groups dt,
.app-card__facts dt {
  color: #6b7280;
}

.app-card__groups dd,
.app-card__facts dd {
  margin: 0;
  color: #111827;
  overflow-wrap: anywhere;
}

.app-card__groups dt {
  font-weight: 600;
  color: #374151;
}

.app-card__facts {
  align-content: start;
  padding: 14px 20px 16px;
  border-left: 1px solid #f0f0f0;
}

.app-card__warn {
  margin: 0;
  font-size: 14px;
  color: var(--el-color-warning);
}

.app-card__warn--danger,
.factory-apps__danger {
  color: var(--el-color-danger);
}

.app-card__suggest {
  margin-left: 8px;
  font-size: 12px;
  color: var(--el-color-warning);
}

.factory-apps__tip {
  margin-top: 4px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}

.factory-apps__muted {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.factory-apps__group {
  margin-bottom: 16px;
}

.factory-apps__group-head {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
  border-bottom: 1px solid #f0f0f0;
}

.factory-apps__group-head h4 {
  margin: 0;
  font-size: 14px;
}

.factory-apps__scopes {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  column-gap: 16px;
  padding-top: 4px;
}

.factory-apps__all {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: center;
  padding-top: 8px;
  border-top: 1px solid #e5e7eb;
}

@media (max-width: 900px) {
  .app-card__body,
  .factory-apps__scopes {
    grid-template-columns: minmax(0, 1fr);
  }

  .app-card__facts {
    border-top: 1px solid #f0f0f0;
    border-left: 0;
  }
}
</style>
