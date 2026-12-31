<template>
  <section class="co-card">
    <div class="co-toolbar">
      <el-input v-model="keyword" placeholder="公司名稱" clearable class="co-keyword" @keyup.enter="search" @clear="search">
        <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
      </el-input>
      <el-button @click="search">查詢</el-button>
    </div>
    <p class="co-hint">
      一個門牌＝一家公司（公司名稱在「門牌設定」維護）。替公司建立「公司管理員」帳號後，對方可登入公司入口（/company）
      自行管理員工、指定審核者與審核設定，且只看得到自己公司的資料。審核開關會影響員工從公司入口新增、修改的預約，以及訪客在訪客機的現場登記；選「免審」時，兩者都直接核准。其他來源（例如由本後臺代為建立）的預約一律需要審核。
    </p>
    <el-alert v-if="loadError" :title="loadError" type="error" :closable="false" show-icon class="co-alert" />
    <el-table v-loading="loading" :data="items" empty-text="沒有符合條件的公司" class="co-table--clickable is-row-clickable" @row-click="handleRowClick">
      <el-table-column label="公司名稱" min-width="180">
        <template #default="{ row }">
          <button type="button" class="co-rowname" :aria-label="`管理 ${row.company_name} 的帳號`" @click.stop="openMembers(row)">{{ row.company_name }}</button>
        </template>
      </el-table-column>
      <el-table-column label="樓層／門牌" width="120">
        <template #default="{ row }">{{ row.floor }}F／{{ row.doorplate }}</template>
      </el-table-column>
      <el-table-column label="預約需審核" width="150" column-key="approval" class-name="co-control">
        <template #default="{ row }">
          <el-switch
            :model-value="row.approval_required"
            :loading="savingId === row.doorplate_id"
            inline-prompt
            active-text="需要"
            inactive-text="免審"
            :before-change="() => toggleApproval(row)"
          />
        </template>
      </el-table-column>
      <el-table-column label="帳號數" width="100">
        <template #default="{ row }">{{ row.member_count }}</template>
      </el-table-column>
      <el-table-column label="公司管理員" width="130">
        <template #default="{ row }">
          <el-tag v-if="row.admin_count > 0" type="success" effect="light">{{ row.admin_count }} 位</el-tag>
          <el-tag v-else type="warning" effect="light">尚未建立</el-tag>
        </template>
      </el-table-column>
    </el-table>
    <el-pagination
      v-if="total > pageSize"
      class="co-pager"
      layout="total, prev, pager, next"
      :total="total"
      :page-size="pageSize"
      :current-page="page"
      @current-change="changePage"
    />

    <!-- 某家公司的帳號 -->
    <el-drawer v-model="drawer.visible" :title="`帳號管理：${drawer.company?.company_name || ''}`" size="760px" @closed="load">
      <div class="co-toolbar">
        <span class="co-spacer"></span>
        <el-button type="primary" @click="openCreate"><i class="fa-solid fa-user-plus co-btn-icon" aria-hidden="true"></i>新增帳號</el-button>
      </div>
      <el-alert v-if="drawer.error" :title="drawer.error" type="error" :closable="false" show-icon class="co-alert" />
      <el-alert v-if="mailWarning" :title="mailWarning" type="warning" :closable="false" show-icon class="co-alert" />
      <el-table v-loading="drawer.loading" :data="drawer.members" empty-text="這家公司還沒有帳號，請先新增一位公司管理員" class="co-table--clickable is-row-clickable" @row-click="handleMemberClick">
        <el-table-column label="帳號" min-width="130">
          <template #default="{ row }">
            <button type="button" class="co-rowname" :aria-label="`編輯帳號 ${row.name}（${row.username}）`" @click.stop="openEdit(row)">{{ row.username }}</button>
          </template>
        </el-table-column>
        <el-table-column prop="name" label="姓名" min-width="110" />
        <el-table-column label="身分" width="110">
          <template #default="{ row }">
            <el-tag :type="TYPE_TAG[row.member_type]" effect="light">{{ MEMBER_TYPE_LABEL[row.member_type] }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="Email" min-width="180">
          <template #default="{ row }">
            <span v-if="row.email">{{ row.email }}</span>
            <el-tag v-else-if="row.member_type === MEMBER_TYPE.ADMIN" type="warning" effect="light">未填，收不到通知</el-tag>
            <span v-else>—</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="90" column-key="actions" class-name="co-control">
          <template #default="{ row }">
            <el-button link type="danger" @click="handleRemove(row)">移除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-drawer>

    <!-- 新增／編輯帳號 -->
    <el-dialog v-model="dialog.visible" :before-close="confirmClose" :title="dialog.id ? '編輯帳號' : '新增帳號'" width="480px" append-to-body>
      <el-form ref="formRef" scroll-to-error :model="form" :rules="rules" :validate-on-rule-change="false" label-width="88px">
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
            <el-radio :value="MEMBER_TYPE.ADMIN">公司管理員</el-radio>
            <el-radio :value="MEMBER_TYPE.APPROVER">審核者</el-radio>
            <el-radio :value="MEMBER_TYPE.EMPLOYEE">一般員工</el-radio>
          </el-radio-group>
        </el-form-item>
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
File: CompanyList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-27
Description: 後臺「公司帳號管理」：替各公司（門牌）建立公司管理員帳號、管理成員，以及設定員工預約是否需要審核。點公司那一列開啟帳號管理，再點帳號那一列編輯（含重設密碼）。
***************************************** */
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  MEMBER_TYPE,
  MEMBER_TYPE_LABEL,
  createCompanyMember,
  fetchCompanies,
  fetchCompanyMembers,
  removeCompanyMember,
  resetCompanyMemberPassword,
  saveCompanyApproval,
  updateCompanyMember,
} from '../../api/guestCompany';
import { useDiscardGuard } from '../../components/useDiscardGuard';

const TYPE_TAG = { 1: 'danger', 2: 'warning', 3: 'info' };
const pageSize = 10;

const keyword = ref('');
const items = ref([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);
const loadError = ref('');
const savingId = ref(null);

async function load(){
  loading.value = true;
  loadError.value = '';
  const result = await fetchCompanies({ keyword: keyword.value, page: page.value, per_page: pageSize });
  loading.value = false;
  if(!result.ok){
    loadError.value = `公司清單載入失敗：${result.message}`;
    return;
  }
  items.value = result.data.items || [];
  total.value = result.data.total ?? 0;
}
function search(){
  page.value = 1;
  load();
}
function changePage(p){
  page.value = p;
  load();
}

// el-switch 的 before-change：送出成功才切換。
async function toggleApproval(row){
  const next = !row.approval_required;
  savingId.value = row.doorplate_id;
  const result = await saveCompanyApproval(row.doorplate_id, next);
  savingId.value = null;
  if(!result.ok){
    ElMessage.error(`儲存失敗：${result.message}`);
    return false;
  }
  row.approval_required = result.data.approval_required;
  ElMessage.success(`${row.company_name}：預約${next ? '需要審核' : '改為免審核'}`);
  return true;
}

// ── 帳號管理抽屜 ──
const drawer = reactive({ visible: false, company: null, members: [], loading: false, error: '' });
async function loadMembers(){
  drawer.loading = true;
  drawer.error = '';
  const result = await fetchCompanyMembers(drawer.company.doorplate_id, { per_page: -1 });
  drawer.loading = false;
  if(!result.ok){
    drawer.error = `帳號清單載入失敗：${result.message}`;
    return;
  }
  drawer.members = result.data.items || [];
}
// 公司的預約與進場通知，後端只寄給「其中一位」公司管理員(不保證是哪一位)，所以每位管理員都要有 Email。
const mailWarning = computed(() => {
  if(drawer.loading || drawer.error || !drawer.members.length) return '';
  const admins = drawer.members.filter((m) => m.member_type === MEMBER_TYPE.ADMIN);
  if(!admins.length) return '這家公司沒有公司管理員，收不到預約與進場通知。';
  const missing = admins.filter((m) => !m.email).length;
  if(!missing) return '';
  if(missing === admins.length) return '公司管理員沒有填 Email，這家公司收不到預約與進場通知。請點帳號補上。';
  return '有公司管理員沒填 Email。通知只寄給其中一位管理員，可能剛好寄不到，請點帳號補上。';
});
function openMembers(row){
  Object.assign(drawer, { visible: true, company: row, members: [], error: '' });
  loadMembers();
}
// 點公司那一列開啟帳號管理；審核開關是獨立操作，不跟著開抽屜，拖曳選字時也不開。
function handleRowClick(row, column){
  if(column?.columnKey === 'approval') return;
  if(window.getSelection()?.toString()) return;
  openMembers(row);
}

// ── 新增／編輯 ──
const formRef = ref(null);
const dialog = reactive({ visible: false, id: null, saving: false, error: '' });
const form = reactive({ username: '', password: '', newPassword: '', name: '', email: '', member_type: MEMBER_TYPE.ADMIN });
// 身分是公司管理員時 Email 必填(通知信寄給管理員)，所以規則跟著身分變。
const rules = computed(() => ({
  username: [
    { required: true, message: '請輸入帳號', trigger: 'blur' },
    { pattern: /^[A-Za-z0-9_.-]{3,50}$/, message: '帳號為 3～50 個英數字、底線、減號或點', trigger: 'blur' },
  ],
  password: [
    { required: true, message: '請輸入密碼', trigger: 'blur' },
    { min: 8, message: '密碼至少 8 個字元', trigger: 'blur' },
  ],
  name: [{ required: true, message: '請輸入姓名', trigger: 'blur' }],
  email: [
    ...(form.member_type === MEMBER_TYPE.ADMIN ? [{ required: true, whitespace: true, message: '公司管理員必須填 Email，通知信才寄得到', trigger: 'blur' }] : []),
    { type: 'email', message: 'Email 格式不正確', trigger: 'blur' },
  ],
  member_type: [{ required: true, message: '請選擇身分', trigger: 'change' }],
  // 編輯時選填：留空代表不重設密碼。
  newPassword: [{ min: 8, message: '密碼至少 8 個字元', trigger: 'blur' }],
}));
// 換身分後，上一個身分留下的 Email 錯誤訊息清掉。
watch(() => form.member_type, () => formRef.value?.clearValidate('email'));
function openCreate(){
  // 還沒有公司管理員時預設選公司管理員，有了就預設一般員工。
  const hasAdmin = drawer.members.some((m) => m.member_type === MEMBER_TYPE.ADMIN);
  Object.assign(form, { username: '', password: '', newPassword: '', name: '', email: '', member_type: hasAdmin ? MEMBER_TYPE.EMPLOYEE : MEMBER_TYPE.ADMIN });
  Object.assign(dialog, { visible: true, id: null, saving: false, error: '' });
  formRef.value?.clearValidate();
}
// 點帳號那一列開啟編輯（含重設密碼）；移除按鈕與拖曳選字不算。
function handleMemberClick(row, column){
  if(column?.columnKey === 'actions') return;
  if(window.getSelection()?.toString()) return;
  openEdit(row);
}
function openEdit(row){
  Object.assign(form, { username: row.username, password: '', newPassword: '', name: row.name, email: row.email || '', member_type: row.member_type });
  Object.assign(dialog, { visible: true, id: row.id, saving: false, error: '' });
  formRef.value?.clearValidate();
}
async function submit(){
  dialog.error = '';
  const valid = await formRef.value.validate().catch(() => false);
  if(!valid) return;
  dialog.saving = true;
  const doorplateId = drawer.company.doorplate_id;
  const email = form.email.trim() || null;
  const result = dialog.id
    ? await updateCompanyMember(doorplateId, dialog.id, { name: form.name.trim(), email, member_type: form.member_type })
    : await createCompanyMember(doorplateId, { username: form.username.trim(), password: form.password, name: form.name.trim(), email, member_type: form.member_type });
  if(!result.ok){
    dialog.saving = false;
    dialog.error = result.message;
    return;
  }
  // 編輯時有填新密碼才重設；資料已存好，密碼失敗時視窗保持開啟，讓使用者看到原因再重試。
  const resetPassword = Boolean(dialog.id && form.newPassword);
  if(resetPassword){
    const reset = await resetCompanyMemberPassword(doorplateId, dialog.id, form.newPassword);
    if(!reset.ok){
      dialog.saving = false;
      dialog.error = `帳號資料已儲存，但密碼重設失敗：${reset.message}`;
      loadMembers();
      return;
    }
  }
  dialog.saving = false;
  if(!dialog.id) ElMessage.success('帳號已建立，可以登入公司入口');
  else ElMessage.success(resetPassword ? '帳號已更新，密碼已重設' : '帳號已更新');
  dialog.visible = false;
  loadMembers();
}

// ── 移除 ──
async function handleRemove(row){
  try{
    await ElMessageBox.confirm(`確定要移除「${row.name}（${row.username}）」嗎？移除後將無法登入公司入口，已建立的預約會保留。`, '移除確認', { type: 'warning', confirmButtonText: '移除', cancelButtonText: '取消' });
  }catch{
    return;
  }
  const result = await removeCompanyMember(drawer.company.doorplate_id, row.id);
  if(!result.ok){
    ElMessage.error(`移除失敗：${result.message}`);
    return;
  }
  ElMessage.success('帳號已移除');
  loadMembers();
}

onMounted(load);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialog.visible, () => form, { busy: () => dialog.saving });
</script>

<style scoped>
.co-card{
  padding: 20px;
  background: #fff;
  border-radius: 8px;
  box-shadow: 0 1px 2px rgba(15, 35, 72, 0.06);
}
.co-toolbar{
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  margin-bottom: 12px;
}
.co-keyword{
  width: 260px;
}
.co-spacer{
  flex: 1;
}
.co-btn-icon{
  margin-right: 6px;
}
.co-hint{
  margin: 0 0 12px;
  color: #6b7280;
  font-size: 13px;
  line-height: 1.7;
}
.co-alert{
  margin-bottom: 12px;
}
/* 點整列開啟帳號管理；公司名稱是按鈕，鍵盤也能操作。 */
.co-table--clickable :deep(.el-table__row){
  cursor: pointer;
}
.co-table--clickable :deep(.el-table__row .co-control){
  cursor: default;
}
.co-rowname{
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
.co-table--clickable :deep(.el-table__row:hover) .co-rowname,
.co-rowname:focus-visible{
  color: var(--el-color-primary);
}
.co-pager{
  justify-content: flex-end;
  margin-top: 16px;
}
</style>
