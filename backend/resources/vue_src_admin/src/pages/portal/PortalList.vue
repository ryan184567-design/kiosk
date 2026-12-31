<template>
  <div class="portal-list">
    <section class="ds__card">
      <div class="ds__toolbar">
        <el-input v-model="keyword" class="ds__keyword" placeholder="關鍵字：入口代碼／名稱" clearable>
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <div class="ds__actions">
          <el-button :loading="loading" @click="loadPortals">
            <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <el-button type="primary" @click="openCreate">
            <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增入口
          </el-button>
        </div>
      </div>

      <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="loadPortals" />

      <el-table v-loading="loading" :data="pageRows" class="ds__table--clickable is-row-clickable" :empty-text="portals.length ? '沒有符合條件的入口' : '還沒有入口，請按「新增入口」建立'" @row-click="handleRowClick">
        <el-table-column label="入口名稱" min-width="160">
          <!-- 整列都能點開編輯；名稱做成按鈕，只用鍵盤的人也能打開。 -->
          <template #default="{ row }"><button type="button" class="ds__rowname" :aria-label="`編輯入口「${row.name}」`" @click.stop="openEdit(row)">{{ row.name }}</button></template>
        </el-table-column>
        <el-table-column prop="portal_key" label="入口代碼" min-width="120" />
        <el-table-column label="僅入口管理員登入" width="160" align="center" column-key="toggle" class-name="ds__control">
          <template #default="{ row }">
            <el-switch :model-value="row.admin_only" :aria-label="`${row.name}：僅入口管理員登入`" @change="(val) => handleToggle(row, 'admin_only', val)" />
          </template>
        </el-table-column>
        <el-table-column label="需要登入才能進入" width="160" align="center" column-key="toggle" class-name="ds__control">
          <template #default="{ row }">
            <el-switch :model-value="row.requires_login" :aria-label="`${row.name}：需要登入才能進入`" @change="(val) => handleToggle(row, 'requires_login', val)" />
          </template>
        </el-table-column>
        <el-table-column label="啟用" width="90" align="center" column-key="toggle" class-name="ds__control">
          <template #default="{ row }">
            <el-switch :model-value="row.is_enabled" :aria-label="`${row.name}：啟用`" @change="(val) => handleToggle(row, 'is_enabled', val)" />
          </template>
        </el-table-column>
      </el-table>

      <div v-if="visibleRows.length > PAGE_SIZE" class="ds__pager">
        <span>共 {{ visibleRows.length }} 個</span>
        <el-pagination v-model:current-page="page" :page-size="PAGE_SIZE" :total="visibleRows.length" layout="prev, pager, next" />
      </div>
    </section>

    <el-dialog v-model="dialogVisible" :before-close="confirmClose" :title="editing ? '編輯入口' : '新增入口'" width="480px">
      <el-form label-width="140px">
        <el-form-item label="入口代碼">
          <el-input v-model="form.portal_key" :disabled="!!editing" placeholder="小寫英數與底線，例如 vendor" />
        </el-form-item>
        <el-form-item label="入口名稱">
          <el-input v-model="form.name" />
        </el-form-item>
        <el-form-item label="僅入口管理員登入">
          <el-switch v-model="form.admin_only" />
        </el-form-item>
        <el-form-item label="需要登入才能進入">
          <el-switch v-model="form.requires_login" />
        </el-form-item>
        <el-form-item label="啟用">
          <el-switch v-model="form.is_enabled" />
        </el-form-item>
      </el-form>
      <el-alert
        title="入口代碼建立後不可變更；新增入口只會建立資料列，實際要讓這個入口的登入與頁面運作，還需要另外開發對應的前端與後端骨架。"
        type="info"
        :closable="false"
        style="margin-bottom: 16px"
      />
      <el-alert v-if="formError" :title="formError" type="error" :closable="false" style="margin-bottom: 16px" />
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSave">儲存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
/* *****************************************
File: PortalList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-13
Description: 端口管理頁面，見 README 9.1。
***************************************** */

import { h, reactive, ref, onMounted } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { authFetch } from '../../stores/auth';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { PAGE_SIZE, useListPaging } from '../../components/useListPaging';
import { useDiscardGuard } from '../../components/useDiscardGuard';

const portals = ref([]);
const { keyword, page, visibleRows, pageRows } = useListPaging(portals, (row) => [row.portal_key, row.name]);
const loading = ref(false);
const loadError = ref('');

const dialogVisible = ref(false);
const editing = ref(null);
const saving = ref(false);
const formError = ref('');
const form = reactive({ portal_key: '', name: '', admin_only: false, requires_login: true, is_enabled: true });

async function loadPortals() {
  loading.value = true;
  loadError.value = '';

  try {
    const res = await authFetch('/api/portals');
    const body = await res.json();

    if (!body.status) {
      loadError.value = body.error_message || '載入入口清單失敗';

      return;
    }

    portals.value = body.data.items;
  } finally {
    loading.value = false;
  }
}

// 三個開關一改就立刻影響誰能進系統，後端不會擋(Callum 2026-12-28)：變更前先說明後果讓使用者確認。
const CURRENT_PORTAL_KEY = 'admin'; // 這個 SPA 固定登入 admin 端口(見 Login.vue)
const TOGGLE_FIELDS = ['admin_only', 'requires_login', 'is_enabled'];

function describeToggle(name, field, value) {
  if (field === 'is_enabled') return value ? `啟用後，「${name}」會重新開放使用。` : `停用後，沒有人能再進入「${name}」。`;
  if (field === 'admin_only') return value ? `開啟後，只有入口管理員能登入「${name}」，其他使用者會無法登入。` : `關閉後，有權限的使用者都能登入「${name}」。`;

  return value ? `開啟後，進入「${name}」要先登入。` : `關閉後，不用登入就能進入「${name}」。`;
}

// 改到自己正在用的管理後臺、而且是往危險方向改時，多講一句最壞的情況。
function selfWarning(field, value) {
  if (field === 'is_enabled' && !value) return '這是你目前使用中的管理後臺，停用後可能連你自己都進不來，屆時要由工程人員從資料庫改回。';
  if (field === 'admin_only' && value) return '這是你目前使用中的管理後臺，如果你不是入口管理員，自己之後也會登入不了。';
  if (field === 'requires_login' && !value) return '這是管理後臺，關閉後任何人不用登入就能打開畫面。';

  return '';
}

async function confirmChanges(row, changes) {
  const lines = [];
  let dangerous = false;

  for (const [field, value] of changes) {
    lines.push(h('p', describeToggle(row.name, field, value)));
    const warning = row.portal_key === CURRENT_PORTAL_KEY ? selfWarning(field, value) : '';

    if (warning) {
      dangerous = true;
      lines.push(h('p', { class: 'portal-confirm__warning' }, warning));
    }
  }

  try {
    await ElMessageBox.confirm(h('div', lines), '變更入口設定', {
      type: dangerous ? 'error' : 'warning',
      confirmButtonText: '確定變更',
      cancelButtonText: '取消',
    });

    return true;
  } catch {
    return false;
  }
}

function openCreate() {
  editing.value = null;
  Object.assign(form, { portal_key: '', name: '', admin_only: false, requires_login: true, is_enabled: true });
  formError.value = '';
  dialogVisible.value = true;
}

// 點列表任一列開啟編輯；開關欄不算，免得按偏了跳出視窗。拖曳選取文字時也不開。
function handleRowClick(row, column) {
  if (column?.columnKey === 'toggle' || window.getSelection()?.toString()) return;
  openEdit(row);
}

function openEdit(row) {
  editing.value = row;
  Object.assign(form, {
    portal_key: row.portal_key,
    name: row.name,
    admin_only: row.admin_only,
    requires_login: row.requires_login,
    is_enabled: row.is_enabled,
  });
  formError.value = '';
  dialogVisible.value = true;
}

async function handleSave() {
  formError.value = '';

  if (editing.value) {
    const changes = TOGGLE_FIELDS.filter((field) => form[field] !== editing.value[field]).map((field) => [field, form[field]]);

    if (changes.length && !(await confirmChanges(editing.value, changes))) return;
  }

  saving.value = true;

  try {
    const path = editing.value ? `/api/portals/${editing.value.id}` : '/api/portals';
    const method = editing.value ? 'PUT' : 'POST';
    const res = await authFetch(path, {
      method,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(form),
    });
    const body = await res.json();

    if (!body.status) {
      formError.value = body.error_message || '儲存失敗';

      return;
    }

    dialogVisible.value = false;
    await loadPortals();
    ElMessage.success('已儲存');
  } finally {
    saving.value = false;
  }
}

// 表格上的開關直接就地切換，不用另外打開編輯對話框——跟表單儲存共用
// 同一支 PUT 端點，只是這裡只送這個端口目前的完整狀態＋剛切換的那個欄位。
async function handleToggle(row, field, value) {
  // 開關綁的是 :model-value，按取消時畫面自然維持原狀。
  if (!(await confirmChanges(row, [[field, value]]))) return;

  const payload = {
    name: row.name,
    admin_only: row.admin_only,
    requires_login: row.requires_login,
    is_enabled: row.is_enabled,
    [field]: value,
  };

  const res = await authFetch(`/api/portals/${row.id}`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const body = await res.json();

  if (!body.status) {
    ElMessage.error(body.error_message || '更新失敗');

    return;
  }

  row[field] = value;
  ElMessage.success('已更新');
}

onMounted(loadPortals);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialogVisible.value, () => form, { busy: () => saving.value });
</script>

<style scoped src="../data-setting/data-setting.css"></style>

<!-- 確認框掛在 body 底下，scoped 樣式套不到。 -->
<style>
.portal-confirm__warning{
  font-weight: 600;
  color: var(--el-color-danger);
}
</style>
