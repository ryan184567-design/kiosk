<template>
  <section class="emp-card">
    <div class="emp-toolbar">
      <el-input v-model="filters.keyword" placeholder="帳號 / 姓名" clearable class="emp-keyword" @keyup.enter="search" @clear="search">
        <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
      </el-input>
      <el-select v-model="filters.member_type" placeholder="全部身分" clearable class="emp-type" @change="search">
        <el-option v-for="(label, value) in MEMBER_TYPE_LABEL" :key="value" :label="label" :value="Number(value)" />
      </el-select>
      <el-button @click="search">查詢</el-button>
      <span class="emp-spacer"></span>
      <el-button type="primary" @click="openCreate"><i class="fa-solid fa-user-plus emp-btn-icon" aria-hidden="true"></i>新增員工</el-button>
    </div>
    <p class="emp-hint">
      審核者可以審核本公司的訪客預約；一般員工只能登記與管理預約。公司管理員帳號由大樓管理後臺建立。點員工那一列可以編輯資料或重設密碼。
    </p>
    <el-alert v-if="loadError" :title="loadError" type="error" :closable="false" show-icon class="emp-alert" />
    <el-table v-loading="loading" :data="items" empty-text="沒有符合條件的員工" :row-class-name="rowClass" @row-click="handleRowClick">
      <el-table-column label="帳號" min-width="140">
        <template #default="{ row }">
          <button v-if="isEditable(row)" type="button" class="emp-rowname" :aria-label="`編輯員工 ${row.name}（${row.username}）`" @click.stop="openEdit(row)">{{ row.username }}</button>
          <template v-else>{{ row.username }}</template>
        </template>
      </el-table-column>
      <el-table-column prop="name" label="姓名" min-width="120" />
      <el-table-column prop="email" label="Email" min-width="180">
        <template #default="{ row }">{{ row.email || '—' }}</template>
      </el-table-column>
      <el-table-column label="身分" width="120">
        <template #default="{ row }">
          <el-tag :type="TYPE_TAG[row.member_type]" effect="light">{{ MEMBER_TYPE_LABEL[row.member_type] }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="created_at" label="建立時間" width="170" />
      <el-table-column label="操作" width="110" column-key="actions" fixed="right">
        <template #default="{ row }">
          <el-button v-if="isEditable(row)" link type="danger" @click="handleRemove(row)">移除</el-button>
          <span v-else class="emp-muted">由後臺管理</span>
        </template>
      </el-table-column>
    </el-table>
    <el-pagination
      v-if="total > pageSize"
      class="emp-pager"
      layout="total, prev, pager, next"
      :total="total"
      :page-size="pageSize"
      :current-page="page"
      @current-change="changePage"
    />

    <!-- 新增／編輯員工 -->
    <el-dialog v-model="dialog.visible" :before-close="confirmClose" :title="dialog.id ? '編輯員工' : '新增員工'" width="480px">
      <el-form ref="formRef" :model="form" :rules="rules" label-width="88px">
        <el-form-item label="帳號" prop="username">
          <el-input v-model="form.username" :disabled="Boolean(dialog.id)" maxlength="50" autocomplete="off" placeholder="英數、底線、減號、點" />
        </el-form-item>
        <el-form-item v-if="!dialog.id" label="密碼" prop="password">
          <el-input v-model="form.password" type="password" show-password maxlength="100" autocomplete="new-password" placeholder="至少 8 個字元" />
        </el-form-item>
        <el-form-item label="姓名" prop="name">
          <el-input v-model="form.name" maxlength="100" />
        </el-form-item>
        <el-form-item label="Email" prop="email">
          <el-input v-model="form.email" maxlength="150" />
        </el-form-item>
        <el-form-item label="身分" prop="member_type">
          <el-radio-group v-model="form.member_type">
            <el-radio :value="MEMBER_TYPE.EMPLOYEE">一般員工</el-radio>
            <el-radio :value="MEMBER_TYPE.APPROVER">審核者</el-radio>
          </el-radio-group>
        </el-form-item>
        <p v-if="dialog.id && form.member_type !== dialog.originalType" class="emp-hint">身分變更後，對方需要重新登入才會生效。</p>
        <el-form-item v-if="dialog.id" label="重設密碼" prop="newPassword">
          <el-input v-model="form.newPassword" type="password" show-password maxlength="100" autocomplete="new-password" placeholder="不修改請留空；要重設請輸入至少 8 個字元" />
        </el-form-item>
      </el-form>
      <el-alert v-if="dialog.error" :title="dialog.error" type="error" :closable="false" show-icon />
      <template #footer>
        <el-button @click="dialog.visible = false">取消</el-button>
        <el-button type="primary" :loading="dialog.saving" @click="submit">儲存</el-button>
      </template>
    </el-dialog>
  </section>
</template>

<script setup>
/* *****************************************
File: EmployeeList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-27
Description: 公司端口「員工管理」：公司管理員新增、編輯、移除本公司員工，並設定誰是審核者。點員工那一列開啟編輯視窗，可同時重設密碼。
***************************************** */
import { onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { createEmployee, fetchEmployees, removeEmployee, resetEmployeePassword, updateEmployee } from '../../api/company';
import { MEMBER_TYPE, MEMBER_TYPE_LABEL } from '../../stores/company';
import { useDiscardGuard } from '../../components/useDiscardGuard';

const TYPE_TAG = { 1: 'danger', 2: 'warning', 3: 'info' };
const pageSize = 10;

const filters = reactive({ keyword: '', member_type: null });
const items = ref([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);
const loadError = ref('');

async function load(){
  loading.value = true;
  loadError.value = '';
  const result = await fetchEmployees({ keyword: filters.keyword, member_type: filters.member_type, page: page.value, per_page: pageSize });
  loading.value = false;
  if(!result.ok){
    loadError.value = `員工清單載入失敗：${result.message}`;
    return;
  }
  items.value = result.data.items || [];
  total.value = result.data.total ?? 0;
  // 移除（或改身分後被篩掉）最後一頁的最後一筆時，目前頁碼會超出範圍：退回最後一頁重新讀取，
  // 否則畫面是空的，而且總筆數不超過一頁時分頁按鈕也不會出現，回不去。
  const lastPage = Math.max(1, Math.ceil(total.value / pageSize));
  if(page.value > lastPage){
    page.value = lastPage;
    await load();
  }
}
function search(){
  page.value = 1;
  load();
}
function changePage(p){
  page.value = p;
  load();
}

// ── 新增／編輯 ──
const formRef = ref(null);
const dialog = reactive({ visible: false, id: null, originalType: null, saving: false, error: '' });
const form = reactive({ username: '', password: '', newPassword: '', name: '', email: '', member_type: MEMBER_TYPE.EMPLOYEE });
const rules = {
  username: [
    { required: true, message: '請輸入帳號', trigger: 'blur' },
    { pattern: /^[A-Za-z0-9_.-]{3,50}$/, message: '帳號為 3～50 個英數字、底線、減號或點', trigger: 'blur' },
  ],
  password: [
    { required: true, message: '請輸入密碼', trigger: 'blur' },
    { min: 8, message: '密碼至少 8 個字元', trigger: 'blur' },
  ],
  name: [{ required: true, message: '請輸入姓名', trigger: 'blur' }],
  email: [{ type: 'email', message: 'Email 格式不正確', trigger: 'blur' }],
  member_type: [{ required: true, message: '請選擇身分', trigger: 'change' }],
  // 編輯時選填：留空代表不重設密碼。
  newPassword: [{ min: 8, message: '密碼至少 8 個字元', trigger: 'blur' }],
};
function openCreate(){
  Object.assign(form, { username: '', password: '', newPassword: '', name: '', email: '', member_type: MEMBER_TYPE.EMPLOYEE });
  Object.assign(dialog, { visible: true, id: null, originalType: null, saving: false, error: '' });
  formRef.value?.clearValidate();
}
// 公司管理員由大樓後臺管理，這裡不能編輯。
const isEditable = (row) => row.member_type !== MEMBER_TYPE.ADMIN;
const rowClass = ({ row }) => (isEditable(row) ? 'emp-row--clickable is-row-clickable' : '');
// 點員工那一列開啟編輯；移除按鈕與拖曳選字不算。
function handleRowClick(row, column){
  if(column?.columnKey === 'actions' || !isEditable(row)) return;
  if(window.getSelection()?.toString()) return;
  openEdit(row);
}
function openEdit(row){
  Object.assign(form, { username: row.username, password: '', newPassword: '', name: row.name, email: row.email || '', member_type: row.member_type });
  Object.assign(dialog, { visible: true, id: row.id, originalType: row.member_type, saving: false, error: '' });
  formRef.value?.clearValidate();
}
async function submit(){
  dialog.error = '';
  const valid = await formRef.value.validate().catch(() => false);
  if(!valid) return;
  dialog.saving = true;
  const email = form.email.trim() || null;
  const result = dialog.id
    ? await updateEmployee(dialog.id, { name: form.name.trim(), email, member_type: form.member_type })
    : await createEmployee({ username: form.username.trim(), password: form.password, name: form.name.trim(), email, member_type: form.member_type });
  if(!result.ok){
    dialog.saving = false;
    dialog.error = result.message;
    return;
  }
  // 編輯時有填新密碼才重設；資料已存好，密碼失敗時視窗保持開啟，讓使用者看到原因再重試。
  const resetPassword = Boolean(dialog.id && form.newPassword);
  if(resetPassword){
    const reset = await resetEmployeePassword(dialog.id, form.newPassword);
    if(!reset.ok){
      dialog.saving = false;
      dialog.error = `員工資料已儲存，但密碼重設失敗：${reset.message}`;
      load();
      return;
    }
  }
  dialog.saving = false;
  if(!dialog.id) ElMessage.success('員工已新增，可以用這組帳號登入公司入口');
  else ElMessage.success(resetPassword ? '員工資料已更新，密碼已重設' : '員工資料已更新');
  dialog.visible = false;
  load();
}

// ── 移除 ──
async function handleRemove(row){
  try{
    await ElMessageBox.confirm(`確定要移除員工「${row.name}（${row.username}）」嗎？移除後將無法登入公司入口，已建立的預約會保留。`, '移除確認', { type: 'warning', confirmButtonText: '移除', cancelButtonText: '取消' });
  }catch{
    return;
  }
  const result = await removeEmployee(row.id);
  if(!result.ok){
    ElMessage.error(`移除失敗：${result.message}`);
    return;
  }
  ElMessage.success('員工已移除');
  load();
}

onMounted(load);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialog.visible, () => form, { busy: () => dialog.saving });
</script>

<style scoped>
.emp-card{
  padding: 20px;
  background: #fff;
  border-radius: 8px;
  box-shadow: 0 1px 2px rgba(15, 35, 72, 0.06);
}
.emp-toolbar{
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
}
.emp-keyword{
  width: 240px;
}
.emp-type{
  width: 150px;
}
.emp-spacer{
  flex: 1;
}
.emp-btn-icon{
  margin-right: 6px;
}
.emp-hint{
  margin: 12px 0;
  color: #6b7280;
  font-size: 13px;
}
.emp-alert{
  margin-bottom: 12px;
}
/* 點整列編輯；帳號是按鈕，鍵盤也能操作。 */
.emp-card :deep(.emp-row--clickable){
  cursor: pointer;
}
.emp-rowname{
  max-width: 100%;
  padding: 0;
  overflow: hidden;
  font: inherit;
  color: inherit;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
  background: none;
  border: 0;
  transition: color var(--app-transition-duration) var(--app-transition-timing);
}
.emp-card :deep(.el-table__row:hover) .emp-rowname,
.emp-rowname:focus-visible{
  color: var(--el-color-primary);
}
.emp-muted{
  color: #9ca3af;
  font-size: 13px;
}
.emp-pager{
  justify-content: flex-end;
  margin-top: 16px;
}
</style>
