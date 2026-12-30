<template>
  <div class="role-list">
    <section class="ds__card">
      <div class="ds__toolbar">
        <el-input v-model="keyword" class="ds__keyword" placeholder="關鍵字：角色名稱" clearable>
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <div class="ds__actions">
          <el-button :loading="loading" @click="loadRoles">
            <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <el-button type="primary" @click="openCreate">
            <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增角色
          </el-button>
        </div>
      </div>

      <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="loadRoles" />

      <el-table v-loading="loading" :data="pageRows" :empty-text="roles.length ? '沒有符合條件的角色' : '還沒有角色，請按「新增角色」建立'">
        <el-table-column prop="name" label="角色名稱" min-width="200" />
        <el-table-column label="權限數量" width="120" align="center">
          <template #default="{ row }">{{ row.permission_codes.length }}</template>
        </el-table-column>
        <el-table-column label="操作" width="180" align="center">
          <template #default="{ row }">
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
        <span>共 {{ visibleRows.length }} 個</span>
        <el-pagination v-model:current-page="page" :page-size="PAGE_SIZE" :total="visibleRows.length" layout="prev, pager, next" />
      </div>
    </section>

    <el-dialog v-model="dialogVisible" :before-close="confirmClose" :title="editing ? '編輯角色' : '新增角色'" width="720px">
      <el-form label-width="100px">
        <el-form-item label="角色名稱">
          <el-input v-model="form.name" />
        </el-form-item>
        <el-form-item label="權限">
          <div class="perm-picker">
            <div class="perm-picker__toolbar">
              <el-input v-model="permFilterText" placeholder="搜尋功能或模組名稱" clearable size="small" class="perm-picker__search" />
              <el-button size="small" @click="setAllExpanded(true)">全部展開</el-button>
              <el-button size="small" @click="setAllExpanded(false)">全部收合</el-button>
              <el-checkbox v-model="showCodes" size="small">顯示權限代碼</el-checkbox>
              <span class="perm-picker__count">已選 {{ form.permission_codes.length }} 筆</span>
            </div>
            <!-- 三層勾選樹：端口（根節點）－模組－介面，勾選父節點會連帶勾選整個
                 分支（el-tree 預設 check-strictly=false 的行為），對應「按端口
                 全給／按模組全給／單個介面給」三種粒度，不用另外寫全選邏輯。 -->
            <el-tree
              ref="permTreeRef"
              :data="permissionTree"
              node-key="id"
              show-checkbox
              :default-expanded-keys="['portal-root']"
              :filter-node-method="filterPermNode"
              class="perm-picker__tree"
              @check="syncCheckedCodes"
            >
              <template #default="{ data }">
                <span class="perm-node">
                  <el-tag v-if="data.verbType" :type="data.verbType" size="small" disable-transitions>{{ data.verbLabel }}</el-tag>
                  <span class="perm-node__label">{{ data.label }}</span>
                  <code v-if="data.code && showCodes" class="perm-node__code">{{ data.code }}</code>
                  <span v-if="selectedCount(data)" class="perm-node__selected">已選 {{ selectedCount(data) }}</span>
                </span>
              </template>
            </el-tree>
          </div>
        </el-form-item>
      </el-form>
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
File: RoleList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-12
Description: 角色管理頁面（列表、新增、編輯、刪除），見 README 7.2、7.4。
權限挑選改成「端口－模組－介面」三層勾選樹（見 GET /api/roles/permission-catalog
的說明），取代舊版扁平的權限碼多選下拉——那種列法要在幾十筆權限碼裡逐一
找碼很不直覺，也沒辦法一次「整個模組全給」。
***************************************** */

import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { authFetch } from '../../stores/auth';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { PAGE_SIZE, useListPaging } from '../../components/useListPaging';
import { useDiscardGuard } from '../../components/useDiscardGuard';

// 模組代碼 → 中文分類名稱(對照側邊欄)。後端新增模組時要在這裡補一筆，沒對照到的原樣顯示代碼。
const MODULE_LABELS = {
  access: '門禁設定',
  advertisement: '廣告管理',
  auth: '登入／個人資料',
  data_setting: '基本資料設定',
  dictionary: '下拉選項管理',
  factory: '廠商 App',
  guest: '訪客管理',
  menu: '選單管理',
  plugin: '擴充功能',
  portal: '入口管理',
  role: '角色管理',
  site: '網站設定',
  system_config: '系統環境設定',
  user: '使用者管理',
};

const roles = ref([]);
const { keyword, page, visibleRows, pageRows } = useListPaging(roles, (row) => [row.name]);
const permissions = ref([]);
const catalogPortal = ref(null);
const loading = ref(false);
const loadError = ref('');
const dialogVisible = ref(false);
const editing = ref(null);
const saving = ref(false);
const formError = ref('');
const form = reactive({ name: '', permission_codes: [] });
const permTreeRef = ref(null);
const permFilterText = ref('');

watch(permFilterText, (val) => {
  permTreeRef.value?.filter(val);
  // 清掉搜尋就收回只看模組清單，不然剛才展開的會一直開著。
  if (!val) setAllExpanded(false);
});

const showCodes = ref(false);

// 根節點(端口)固定展開，只展開／收合各模組。
function setAllExpanded(expanded) {
  const nodes = Object.values(permTreeRef.value?.store?.nodesMap || {});

  for (const node of nodes) {
    if (node.data.id !== 'portal-root') node.expanded = expanded;
  }
}

// 模組收合時也看得出裡面勾了幾個。
function selectedCount(data) {
  if (!String(data.id).startsWith('module:')) return 0;

  return data.children.filter((child) => form.permission_codes.includes(child.id)).length;
}

// 依權限碼最後一段推斷增/刪/改/查，讓同一個模組底下的介面能依 CRUD
// 意義排在一起、貼上顏色標籤，而不是照代碼字母序雜亂排列。
function classifyVerb(code) {
  const last = code.split('.').pop().toLowerCase();

  if (/destroy|delete|revoke/.test(last)) return { label: '刪除', order: 3, type: 'danger' };
  if (/store|create|grant/.test(last)) return { label: '新增', order: 1, type: 'success' };
  if (/update|edit|password|reset/.test(last)) return { label: '修改', order: 2, type: 'warning' };
  if (/index|list|show|item|search|option|entry|view|profile|catalog/.test(last)) return { label: '查詢', order: 0, type: 'info' };

  return { label: '其他', order: 4, type: 'info' };
}

// 三層樹：根節點＝目前端口（勾選＝端口全給）－模組（勾選＝模組全給）－
// 個別介面（單介面給）。el-tree 預設父子勾選會連動，不用自己刻全選邏輯。
const permissionTree = computed(() => {
  const modules = {};

  for (const perm of permissions.value) {
    const verb = classifyVerb(perm.code);

    modules[perm.module_code] ??= { id: `module:${perm.module_code}`, label: MODULE_LABELS[perm.module_code] || perm.module_code, children: [] };
    modules[perm.module_code].children.push({
      id: perm.code,
      code: perm.code,
      // 後端說明裡給工程師看的「（供…）」註記拿掉。
      label: (perm.summary || perm.code).replace(/（供[^）]*）/g, ''),
      verbLabel: verb.label,
      verbType: verb.type,
      order: verb.order,
    });
  }

  const moduleNodes = Object.values(modules).map((m) => {
    m.children.sort((a, b) => a.order - b.order || a.code.localeCompare(b.code));
    m.label = `${m.label}（${m.children.length}）`;

    return m;
  });

  moduleNodes.sort((a, b) => a.label.localeCompare(b.label, 'zh-Hant'));

  const portalName = catalogPortal.value ? `${catalogPortal.value.name}（${catalogPortal.value.portal_key}）` : '目前入口';

  return [{ id: 'portal-root', label: `入口：${portalName}`, children: moduleNodes }];
});

function filterPermNode(value, data, node) {
  if (!value) return true;

  const keyword = value.toLowerCase();
  // 搜到模組名稱時，底下的權限也要一起顯示。
  const moduleLabel = String(node.parent?.data?.id || '').startsWith('module:') ? node.parent.data.label : '';

  return [data.label, data.code, moduleLabel].some((text) => String(text || '').toLowerCase().includes(keyword));
}

// el-tree 沒有反向的「checked-keys 變動」事件可以直接雙向綁定 form，
// 改成在使用者勾選時，用 getCheckedKeys(true) 只取葉節點（實際權限碼），
// 忽略 module/portal-root 這種合成節點的 key，同步回 form 供送出使用。
function syncCheckedCodes() {
  form.permission_codes = permTreeRef.value?.getCheckedKeys(true) || [];
}

async function loadRoles() {
  loading.value = true;
  loadError.value = '';

  try {
    const res = await authFetch('/api/roles?per_page=-1');
    const body = await res.json();

    if (!body.status) {
      loadError.value = body.error_message || '載入角色清單失敗';

      return;
    }

    roles.value = body.data.items;
  } finally {
    loading.value = false;
  }
}

async function loadPermissionCatalog() {
  const res = await authFetch('/api/roles/permission-catalog?per_page=-1');
  const body = await res.json();

  if (body.status) {
    permissions.value = body.data.items;
    catalogPortal.value = body.data.portal;
  }
}

// 對話框開啟當下 el-tree 才會掛載（el-dialog 預設延遲渲染 slot 內容），
// 這裡等下一個 tick 才呼叫 setCheckedKeys，不然 permTreeRef 還是 null。
function applyCheckedKeys() {
  permFilterText.value = '';
  nextTick(() => {
    setAllExpanded(false);
    permTreeRef.value?.setCheckedKeys(form.permission_codes);
  });
}

function openCreate() {
  editing.value = null;
  form.name = '';
  form.permission_codes = [];
  formError.value = '';
  dialogVisible.value = true;
  applyCheckedKeys();
}

function openEdit(row) {
  editing.value = row;
  form.name = row.name;
  form.permission_codes = [...row.permission_codes];
  formError.value = '';
  dialogVisible.value = true;
  applyCheckedKeys();
}

async function handleSave() {
  formError.value = '';
  saving.value = true;

  try {
    const path = editing.value ? `/api/roles/${editing.value.id}` : '/api/roles';
    const method = editing.value ? 'PUT' : 'POST';
    const res = await authFetch(path, {
      method,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ name: form.name, permission_codes: form.permission_codes }),
    });
    const body = await res.json();

    if (!body.status) {
      formError.value = body.error_message || '儲存失敗';

      return;
    }

    dialogVisible.value = false;
    await loadRoles();
    ElMessage.success('已儲存');
  } finally {
    saving.value = false;
  }
}

async function handleDelete(row) {
  try {
    await ElMessageBox.confirm(`確定要刪除角色「${row.name}」嗎？`, '刪除確認', { type: 'warning' });
  } catch {
    return;
  }

  const res = await authFetch(`/api/roles/${row.id}`, { method: 'DELETE' });
  const body = await res.json();

  if (!body.status) {
    ElMessage.error(body.error_message || '刪除失敗');

    return;
  }

  ElMessage.success('已刪除');
  await loadRoles();
}

onMounted(() => {
  loadRoles();
  loadPermissionCatalog();
});
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialogVisible.value, () => [form.name, [...(permTreeRef.value?.getCheckedKeys(true) || [])].sort()], { busy: () => saving.value });
</script>

<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
.perm-picker {
  width: 100%;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
}

.perm-picker__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px;
  border-bottom: 1px solid #ebeef5;
}

.perm-picker__search {
  width: 200px;
}

.perm-picker__toolbar .el-button + .el-button {
  margin-left: 0;
}

.perm-node__selected {
  color: var(--el-color-primary);
  font-size: 12px;
}

.perm-picker__count {
  margin-left: auto;
  color: #909399;
  font-size: 12px;
  white-space: nowrap;
}

.perm-picker__tree {
  max-height: 360px;
  overflow-y: auto;
  padding: 4px 8px;
}

.perm-node {
  display: flex;
  align-items: center;
  gap: 6px;
}

.perm-node__label {
  color: #303133;
}

.perm-node__code {
  color: #b0b3b8;
  font-size: 12px;
}
</style>
