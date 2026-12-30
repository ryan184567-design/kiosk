<template>
  <div class="dict-list">
    <section class="ds__card">
      <div class="ds__toolbar">
        <el-input v-model="keyword" class="ds__keyword" placeholder="關鍵字：代碼／名稱／說明" clearable>
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <div class="ds__actions">
          <el-button :loading="loading" @click="loadDictionaries">
            <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <el-button type="primary" @click="openCreate">
            <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增選項類別
          </el-button>
        </div>
      </div>

      <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="loadDictionaries" />

      <el-table v-loading="loading" :data="pageRows" :empty-text="dictionaries.length ? '沒有符合條件的選項類別' : '還沒有選項類別，請按「新增選項類別」建立'">
        <el-table-column prop="name" label="名稱" min-width="150" />
        <el-table-column prop="code" label="代碼" min-width="180" />
        <el-table-column prop="description" label="說明" min-width="260" />
        <el-table-column prop="items_count" label="選項數" width="90" align="center" />
        <el-table-column label="狀態" width="90" align="center">
          <template #default="{ row }">
            <el-tag :type="row.is_enabled ? 'success' : 'info'">{{ row.is_enabled ? '啟用' : '停用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="260" align="center">
          <template #default="{ row }">
            <el-button link type="primary" @click="openItems(row)">
              <i class="fa-solid fa-list ds__icon" aria-hidden="true"></i>選項管理
            </el-button>
            <el-button link type="primary" @click="openEdit(row)">
              <i class="fa-regular fa-pen-to-square ds__icon" aria-hidden="true"></i>編輯
            </el-button>
            <el-button link type="danger" @click="handleDelete(row)">
              <i class="fa-regular fa-trash-can ds__icon" aria-hidden="true"></i>刪除
            </el-button>
          </template>
        </el-table-column>
      </el-table>

      <div v-if="visibleRows.length > PAGE_SIZE" class="ds__pager">
        <span>共 {{ visibleRows.length }} 筆</span>
        <el-pagination v-model:current-page="page" :page-size="PAGE_SIZE" :total="visibleRows.length" layout="prev, pager, next" />
      </div>
    </section>

    <el-dialog v-model="dialogVisible" :before-close="confirmClose" :title="editing ? '編輯選項類別' : '新增選項類別'" width="500px">
      <el-form label-width="90px">
        <el-form-item label="代碼">
          <el-input v-model="form.code" :disabled="!!editing" placeholder="例如 user_status" />
        </el-form-item>
        <el-form-item label="名稱">
          <el-input v-model="form.name" />
        </el-form-item>
        <el-form-item label="說明">
          <el-input v-model="form.description" />
        </el-form-item>
        <el-form-item label="啟用">
          <el-switch v-model="form.is_enabled" />
        </el-form-item>
      </el-form>
      <el-alert v-if="formError" :title="formError" type="error" :closable="false" style="margin-bottom: 16px" />
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSave">儲存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="itemsDialogVisible" :title="`選項管理：${activeDictionary?.name}`" width="700px">
      <div class="dict-list__toolbar">
        <el-button type="primary" size="small" @click="openItemCreate">新增選項</el-button>
      </div>
      <el-table :data="items" v-loading="itemsLoading">
        <el-table-column prop="value" label="值" width="160" />
        <el-table-column prop="label" label="顯示文字" width="200" />
        <el-table-column label="狀態" width="90">
          <template #default="{ row }">
            <el-tag :type="row.is_enabled ? 'success' : 'info'">{{ row.is_enabled ? '啟用' : '停用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作">
          <template #default="{ row }">
            <el-button link type="primary" @click="openItemEdit(row)">
              <i class="fa-regular fa-pen-to-square ds__icon" aria-hidden="true"></i>編輯
            </el-button>
            <el-button link type="danger" @click="handleItemDelete(row)">
              <i class="fa-regular fa-trash-can ds__icon" aria-hidden="true"></i>刪除
            </el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-dialog>

    <el-dialog v-model="itemFormVisible" :before-close="confirmCloseItem" :title="editingItem ? '編輯選項' : '新增選項'" width="450px" append-to-body>
      <el-form label-width="90px">
        <el-form-item label="值">
          <el-input v-model="itemForm.value" />
        </el-form-item>
        <el-form-item label="顯示文字">
          <el-input v-model="itemForm.label" />
        </el-form-item>
        <el-form-item label="啟用">
          <el-switch v-model="itemForm.is_enabled" />
        </el-form-item>
      </el-form>
      <el-alert v-if="itemFormError" :title="itemFormError" type="error" :closable="false" style="margin-bottom: 16px" />
      <template #footer>
        <el-button @click="itemFormVisible = false">取消</el-button>
        <el-button type="primary" :loading="itemSaving" @click="handleItemSave">儲存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
/* *****************************************
File: DictionaryList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-12
Description: 資料字典管理頁面（類型 CRUD ＋ 項目 CRUD），見 README 17.3。
***************************************** */

import { reactive, ref, onMounted } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { authFetch } from '../../stores/auth';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { PAGE_SIZE, useListPaging } from '../../components/useListPaging';
import { useDiscardGuard } from '../../components/useDiscardGuard';

const dictionaries = ref([]);
const { keyword, page, visibleRows, pageRows } = useListPaging(dictionaries, (row) => [row.code, row.name, row.description]);
const loading = ref(false);
const loadError = ref('');
const dialogVisible = ref(false);
const editing = ref(null);
const saving = ref(false);
const formError = ref('');
const form = reactive({ code: '', name: '', description: '', is_enabled: true });

const activeDictionary = ref(null);
const items = ref([]);
const itemsLoading = ref(false);
const itemsDialogVisible = ref(false);

const itemFormVisible = ref(false);
const editingItem = ref(null);
const itemSaving = ref(false);
const itemFormError = ref('');
const itemForm = reactive({ value: '', label: '', is_enabled: true });

async function loadDictionaries() {
  loading.value = true;
  loadError.value = '';

  try {
    const res = await authFetch('/api/dictionaries');
    const body = await res.json();

    if (!body.status) {
      loadError.value = body.error_message || '載入選項類別清單失敗';

      return;
    }

    dictionaries.value = body.data.items;
  } finally {
    loading.value = false;
  }
}

function openCreate() {
  editing.value = null;
  Object.assign(form, { code: '', name: '', description: '', is_enabled: true });
  formError.value = '';
  dialogVisible.value = true;
}

function openEdit(row) {
  editing.value = row;
  Object.assign(form, { code: row.code, name: row.name, description: row.description, is_enabled: row.is_enabled });
  formError.value = '';
  dialogVisible.value = true;
}

async function handleSave() {
  formError.value = '';
  saving.value = true;

  try {
    const path = editing.value ? `/api/dictionaries/${editing.value.id}` : '/api/dictionaries';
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
    await loadDictionaries();
    ElMessage.success('已儲存');
  } finally {
    saving.value = false;
  }
}

async function handleDelete(row) {
  try {
    await ElMessageBox.confirm(`確定要刪除選項類別「${row.name}」嗎？`, '刪除確認', { type: 'warning' });
  } catch {
    return;
  }

  const res = await authFetch(`/api/dictionaries/${row.id}`, { method: 'DELETE' });
  const body = await res.json();

  if (!body.status) {
    ElMessage.error(body.error_message || '刪除失敗');

    return;
  }

  ElMessage.success('已刪除');
  await loadDictionaries();
}

async function openItems(row) {
  activeDictionary.value = row;
  itemsDialogVisible.value = true;
  await loadItems();
}

async function loadItems() {
  itemsLoading.value = true;

  try {
    const res = await authFetch(`/api/dictionaries/${activeDictionary.value.id}/items`);
    const body = await res.json();

    items.value = body.status ? body.data : [];
  } finally {
    itemsLoading.value = false;
  }
}

function openItemCreate() {
  editingItem.value = null;
  Object.assign(itemForm, { value: '', label: '', is_enabled: true });
  itemFormError.value = '';
  itemFormVisible.value = true;
}

function openItemEdit(row) {
  editingItem.value = row;
  Object.assign(itemForm, { value: row.value, label: row.label, is_enabled: row.is_enabled });
  itemFormError.value = '';
  itemFormVisible.value = true;
}

async function handleItemSave() {
  itemFormError.value = '';
  itemSaving.value = true;

  try {
    const base = `/api/dictionaries/${activeDictionary.value.id}/items`;
    const path = editingItem.value ? `${base}/${editingItem.value.id}` : base;
    const method = editingItem.value ? 'PUT' : 'POST';
    const res = await authFetch(path, {
      method,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(itemForm),
    });
    const body = await res.json();

    if (!body.status) {
      itemFormError.value = body.error_message || '儲存失敗';

      return;
    }

    itemFormVisible.value = false;
    await loadItems();
    await loadDictionaries();
    ElMessage.success('已儲存');
  } finally {
    itemSaving.value = false;
  }
}

async function handleItemDelete(row) {
  try {
    await ElMessageBox.confirm(`確定要刪除選項「${row.label}」嗎？`, '刪除確認', { type: 'warning' });
  } catch {
    return;
  }

  const res = await authFetch(`/api/dictionaries/${activeDictionary.value.id}/items/${row.id}`, { method: 'DELETE' });
  const body = await res.json();

  if (!body.status) {
    ElMessage.error(body.error_message || '刪除失敗');

    return;
  }

  ElMessage.success('已刪除');
  await loadItems();
  await loadDictionaries();
}

onMounted(loadDictionaries);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialogVisible.value, () => form, { busy: () => saving.value });
const confirmCloseItem = useDiscardGuard(() => itemFormVisible.value, () => itemForm, { busy: () => itemSaving.value });
</script>

<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
.dict-list__toolbar {
  margin-bottom: 16px;
  display: flex;
  gap: 8px;
}
</style>
