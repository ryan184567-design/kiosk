<template>
  <section class="ds__card">
    <div class="ds__toolbar">
      <div class="ds__actions">
        <el-button :loading="loading" @click="load">
          <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
        </el-button>
        <el-button type="primary" @click="openDialog(null)">
          <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增 API
        </el-button>
      </div>
    </div>
    <p class="ds__note"><i class="fa-solid fa-circle-info ds__icon" aria-hidden="true"></i>系統用名稱為「{{ SYSTEM_NAME }}」的網址連接門禁主機，報到、離場與樓層權限設定都需要它。</p>
    <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="load" />
    <el-table v-loading="loading" :data="items" class="ds__table--clickable is-row-clickable" empty-text="還沒有設定門禁 API" @row-click="handleRowClick">
      <el-table-column label="API 名稱" min-width="160">
        <!-- 整列都能點開編輯；名稱做成按鈕，只用鍵盤的人也能打開。 -->
        <template #default="{ row }"><button type="button" class="ds__rowname" :aria-label="`編輯 API ${row.name}`" @click.stop="openDialog(row)">{{ row.name }}</button></template>
      </el-table-column>
      <el-table-column label="API 網址" prop="url" min-width="320" />
      <el-table-column label="狀態" width="110" align="center">
        <template #default="{ row }">
          <el-tag :type="Number(row.status) === 1 ? 'success' : 'info'">{{ Number(row.status) === 1 ? '使用中' : '未使用' }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column label="操作" column-key="actions" width="100" align="center" class-name="ds__control">
        <template #default="{ row }">
          <el-button link type="danger" :loading="busyId === row.id" @click="handleDelete(row)">
            <i class="fa-regular fa-trash-can ds__icon" aria-hidden="true"></i>刪除
          </el-button>
        </template>
      </el-table-column>
    </el-table>
    <el-dialog v-model="dialogVisible" :before-close="confirmClose" :title="editing ? '編輯 API' : '新增 API'" width="520px">
      <el-form ref="formRef" scroll-to-error :model="form" :rules="rules" label-position="top" @submit.prevent="handleSave">
        <el-form-item label="API 名稱" prop="name">
          <el-input v-model="form.name" maxlength="200" />
          <p class="ds__hint">連接門禁主機的那一筆，名稱要是「{{ SYSTEM_NAME }}」（大小寫相同）。</p>
        </el-form-item>
        <el-form-item label="API 網址" prop="url">
          <el-input v-model="form.url" maxlength="500" placeholder="例如 http://192.168.4.2:83/Building/API/" />
          <p class="ds__hint">結尾要有「/」，沒打的話儲存時會自動補上。</p>
        </el-form-item>
        <el-form-item v-if="editing" label="狀態" prop="status">
          <el-radio-group v-model="form.status">
            <el-radio :value="1">使用中</el-radio>
            <el-radio :value="0">未使用</el-radio>
          </el-radio-group>
          <p class="ds__hint">目前改成「未使用」不會中斷連線，要停用請刪除這一筆。</p>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSave">{{ editing ? '儲存' : '新增' }}</el-button>
      </template>
    </el-dialog>
  </section>
</template>
<script setup>
/* *****************************************
File: ApiSettingList.vue
Author: Callum
Date: 2026-11-27
Description: 門禁設定「門禁API設定」：門禁主機 API 網址的列表、新增、編輯（點列表任一列）、刪除。沒有設計稿，依現有 API 規劃。
***************************************** */
// 後端行為（AccessService::get_building_plus_url）：取第一筆名稱為 BuildingPlus 的資料（不看狀態），網址後面直接接上方法名稱。
// 所以名稱不能重複、網址結尾要有「/」，由這裡把關。
import { nextTick, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { createAccessApi, deleteAccessApi, fetchAccessApis, updateAccessApi } from '../../api/access';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { useDiscardGuard } from '../../components/useDiscardGuard';
const SYSTEM_NAME = 'BuildingPlus';
const items = ref([]);
const loading = ref(false);
const loadError = ref('');
const busyId = ref(null);
async function load(){
  loading.value = true;
  loadError.value = '';
  const result = await fetchAccessApis();
  loading.value = false;
  if(result.ok) items.value = result.data.items || [];
  else loadError.value = `門禁 API 載入失敗：${result.message}`;
  return result;
}
const dialogVisible = ref(false);
const saving = ref(false);
const editing = ref(null); // 正在編輯的資料；null＝新增
const formRef = ref(null);
const form = reactive({ name: '', url: '', status: 1 });
const sameName = (a, b) => a.trim().toLowerCase() === b.trim().toLowerCase();
const rules = {
  name: [
    { required: true, whitespace: true, message: '請輸入 API 名稱', trigger: 'blur' },
    { validator: (_r, v, done) => done(items.value.some((a) => a.id !== editing.value?.id && sameName(a.name || '', v || '')) ? new Error('這個名稱已經存在') : undefined), trigger: 'blur' },
  ],
  url: [
    { required: true, whitespace: true, message: '請輸入 API 網址', trigger: 'blur' },
    { pattern: /^\s*https?:\/\/\S+\s*$/i, message: '網址要以 http:// 或 https:// 開頭，且不能有空白', trigger: 'blur' },
  ],
};
// 點列表任一列開啟編輯；「操作」欄是刪除，點到旁邊的空白不開，免得按偏了跳出視窗。
// 在表格上拖曳選取文字(例如要複製內容)時也不開。
function handleRowClick(row, column){
  if(column?.columnKey === 'actions') return;
  if(window.getSelection()?.toString()) return;
  openDialog(row);
}
async function openDialog(row){
  editing.value = row;
  form.name = row?.name ?? (items.value.some((a) => a.name === SYSTEM_NAME) ? '' : SYSTEM_NAME);
  form.url = row?.url ?? '';
  form.status = row ? Number(row.status) : 1;
  dialogVisible.value = true;
  await nextTick();
  formRef.value?.clearValidate();
}
async function handleSave(){
  if(saving.value) return;
  saving.value = true;
  try{
    const latest = await load(); // 用最新資料檢查名稱重複
    if(!latest.ok){
      ElMessage.error(`無法確認目前的資料：${latest.message}`);
      return;
    }
    if(!(await formRef.value.validate().catch(() => false))) return;
    const name = form.name.trim();
    const trimmed = form.url.trim();
    const url = trimmed.endsWith('/') ? trimmed : `${trimmed}/`;
    const result = editing.value
      ? await updateAccessApi(editing.value.id, { name, url, status: form.status })
      : await createAccessApi({ name, url });
    if(!result.ok){
      ElMessage.error(result.message);
      return;
    }
    dialogVisible.value = false;
    ElMessage.success(editing.value ? `已儲存 ${name}` : `已新增 ${name}`);
    await load();
  }finally{
    saving.value = false;
  }
}
async function handleDelete(row){
  const warning = row.name === SYSTEM_NAME ? '刪除後訪客機無法完成報到與離場。' : '';
  const confirmed = await ElMessageBox.confirm(`確定要刪除「${row.name}」嗎？${warning}`, '刪除 API', { confirmButtonText: '刪除', cancelButtonText: '取消', type: 'warning' })
    .then(() => true, () => false);
  if(!confirmed) return;
  busyId.value = row.id;
  const result = await deleteAccessApi(row.id);
  busyId.value = null;
  if(result.ok) ElMessage.success(`已刪除 ${row.name}`);
  else ElMessage.error(result.message);
  await load();
}
onMounted(load);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialogVisible.value, () => form, { busy: () => saving.value });
</script>
<style scoped src="../data-setting/data-setting.css"></style>
