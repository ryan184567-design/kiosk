<template>
  <div class="clr">
    <LoadErrorAlert v-if="loadError" class="clr__notice" :message="loadError" @retry="load" />
    <section v-loading="loading" class="clr__card">
      <h2 class="clr__title">訪客資料定期清除</h2>
      <p class="clr__note">
        <i class="fa-solid fa-circle-info clr__icon" aria-hidden="true"></i>系統每天凌晨01:00會自動清除超過保留時間的預約單與訪客資料，以拜訪日期為準。
        <strong class="clr__warn">清除後無法復原，身分證資料與影像會一併刪除（資料查閱紀錄會保留）。</strong>
      </p>
      <el-form ref="formRef" :model="form" :rules="rules" label-width="96px" class="clr__form" @submit.prevent="handleSave">
        <el-form-item label="保留時間" prop="time_value">
          <div class="clr__row">
            <el-input-number v-model="form.time_value" :min="1" :max="9999" :step="1" :precision="0" :disabled="!loaded" controls-position="right" class="clr__number" aria-label="保留時間數值" />
            <el-select v-model="form.time_type" :disabled="!loaded" class="clr__unit" aria-label="保留時間單位">
              <el-option v-for="u in UNITS" :key="u.value" :label="u.label" :value="u.value" />
            </el-select>
          </div>
        </el-form-item>
        <el-form-item v-if="loaded" label="清除範圍">
          <span class="clr__summary">
            <template v-if="preview">
              {{ dirty ? '儲存後，' : '' }}下次清除（{{ preview.run }} 01:00）會刪除拜訪日期 {{ preview.last }}（含）以前的資料。
              <span class="clr__hint">之後每天跟著往後推。</span>
            </template>
            <template v-else>—</template>
          </span>
        </el-form-item>
      </el-form>
      <footer class="clr__footer">
        <span v-if="savedAt" class="clr__saved">最後儲存：{{ savedAt }}</span>
        <el-button :disabled="!dirty || saving" @click="reset">還原變更</el-button>
        <el-button type="primary" :loading="saving" :disabled="!loaded || !dirty" @click="handleSave">儲存設定</el-button>
      </footer>
    </section>
  </div>
</template>
<script setup>
/* ************************************************************************************************
File: ClearSetting.vue
Author: Callum
Date: 2026-12-15
Description: 訪客管理「資料清除設定」：設定訪客資料的保留時間(日／月／年)，超過的由後端排程每天清除。
*************************************************************************************************** */
// 後端 GuestClearController：GET／PUT /api/guest/clear。
// 沒有讀到目前設定前不能編輯，避免用預設值蓋掉原本的設定。
import { computed, h, nextTick, onMounted, reactive, ref } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { fetchClearSetting, saveClearSetting } from '../../api/guest';
import LoadErrorAlert from './components/LoadErrorAlert.vue';
// 後端 time_type：0=日、1=月、2=年。
const UNITS = [
  { value: 0, label: '日' },
  { value: 1, label: '月' },
  { value: 2, label: '年' },
];
const formRef = ref(null);
const loading = ref(false);
const loaded = ref(false);
const loadError = ref('');
const saving = ref(false);
const savedAt = ref('');
const form = reactive({ time_type: 0, time_value: 180 });
let settingId = null;
const snapshot = ref('');
const serialize = () => JSON.stringify([form.time_type, form.time_value]);
const dirty = computed(() => loaded.value && serialize() !== snapshot.value);
const rules = {
  time_value: [{
    validator: (_r, value, done) => done(Number.isInteger(value) && value >= 1 ? undefined : new Error('保留時間至少 1')),
    trigger: 'change',
  }],
};
const pad = (n) => String(n).padStart(2, '0');
const formatDate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const formatRun = (d) => `${pad(d.getMonth() + 1)}/${pad(d.getDate())}`;
// 排程每天 01:00 執行：過了 01:00，下次就是明天。
function nextRunDate(){
  const now = new Date();
  const run = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  if(now.getHours() >= 1) run.setDate(run.getDate() + 1);
  return run;
}
// 跟後端清除指令同一套算法：執行日往前推N日／月／年，早於該日的才會被清掉；
// 所以回傳「會被刪掉的最後一個拜訪日期（含）」＝再往前一天。
function lastClearedDate(run, type, value){
  const d = new Date(run);
  if(type === 1) d.setMonth(d.getMonth() - value);
  else if(type === 2) d.setFullYear(d.getFullYear() - value);
  else d.setDate(d.getDate() - value);
  d.setDate(d.getDate() - 1);
  return d;
}
const preview = computed(() => {
  const value = Number(form.time_value);
  if(!Number.isInteger(value) || value < 1) return null;
  const run = nextRunDate();
  return { run: formatRun(run), last: formatDate(lastClearedDate(run, form.time_type, value)) };
});
function apply(data){
  settingId = data.id;
  form.time_type = Number(data.time_type) || 0;
  form.time_value = Number(data.time_value) || 1;
  snapshot.value = serialize();
  nextTick(() => formRef.value?.clearValidate());
}
async function load(){
  loading.value = true;
  loadError.value = '';
  const res = await fetchClearSetting();
  loading.value = false;
  if(!res.ok){
    loadError.value = res.message;
    return;
  }
  apply(res.data);
  loaded.value = true;
}
function reset(){
  const [type, value] = JSON.parse(snapshot.value);
  form.time_type = type;
  form.time_value = value;
  nextTick(() => formRef.value?.clearValidate());
}
// 保留時間變短會多刪資料(例如只把單位從「年」改成「日」)，用紅色按鈕並列出改前改後。
// 用兩者下次會刪到哪一天來比，單位不同也比得出來。
function confirmSave(){
  const run = nextRunDate();
  const [savedType, savedValue] = JSON.parse(snapshot.value);
  const before = lastClearedDate(run, savedType, savedValue);
  const after = lastClearedDate(run, form.time_type, form.time_value);
  const runText = `${formatRun(run)} 01:00`;
  if(after > before){
    const message = h('div', [
      h('div', '保留時間變短了，會多刪除一些資料。'),
      h('div', `原本：刪除 ${formatDate(before)}（含）以前`),
      h('div', `改完：刪除 ${formatDate(after)}（含）以前`),
      h('div', `下次清除是 ${runText}，刪除後無法復原。`),
    ]);
    // 不自動聚焦確認鈕，避免連按 Enter 就送出。
    return ElMessageBox.confirm(message, '縮短保留時間', {
      type: 'warning', confirmButtonText: '確定縮短', cancelButtonText: '取消', confirmButtonType: 'danger', autofocus: false,
    });
  }
  return ElMessageBox.confirm(
    `下次清除（${runText}）起，拜訪日期 ${formatDate(after)}（含）以前的資料會被刪除，刪除後無法復原。確定要儲存嗎？`,
    '儲存資料清除設定',
    { type: 'warning', confirmButtonText: '儲存', cancelButtonText: '取消' },
  );
}
async function handleSave(){
  if(!loaded.value || saving.value || !dirty.value) return;
  const valid = await formRef.value.validate().catch(() => false);
  if(!valid) return;
  try{
    await confirmSave();
  }catch{
    return;
  }
  saving.value = true;
  const res = await saveClearSetting(settingId, { time_type: form.time_type, time_value: form.time_value });
  saving.value = false;
  if(!res.ok){
    ElMessage.error(res.message);
    return;
  }
  apply(res.data);
  savedAt.value = new Date().toLocaleString('zh-TW', { hour12: false });
  ElMessage.success('已儲存');
}
// 有沒儲存的修改時離開頁面，先確認。
onBeforeRouteLeave(async () => {
  if(!dirty.value) return true;
  try{
    await ElMessageBox.confirm('有尚未儲存的修改，離開後會遺失。', '尚未儲存', { type: 'warning', confirmButtonText: '離開', cancelButtonText: '留在這頁' });
    return true;
  }catch{
    return false;
  }
});
onMounted(load);
</script>
<style scoped>
.clr__card{
  max-width: 640px;
  padding: 24px;
  background-color: #ffffff;
  border: 1px solid #e6eaf0;
  border-radius: 8px;
}
.clr__title{
  margin: 0 0 8px;
  font-size: 18px;
  font-weight: 700;
  color: #1f2937;
}
.clr__note{
  margin: 0 0 20px;
  font-size: 13px;
  line-height: 1.6;
  color: #6b7280;
}
.clr__icon{
  margin-right: 6px;
}
.clr__warn{
  display: block;
  padding-left: 19px;
  font-weight: 500;
  color: #b91c1c;
}
.clr__notice{
  margin-bottom: 16px;
}
.clr__row{
  display: flex;
  gap: 12px;
  align-items: center;
}
.clr__number{
  width: 160px;
}
.clr__unit{
  width: 100px;
}
.clr__summary{
  padding: 5px 0;
  font-size: 14px;
  line-height: 1.6;
  color: #374151;
}
.clr__hint{
  display: block;
  font-size: 13px;
  color: #6b7280;
}
.clr__footer{
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: flex-end;
  padding-top: 16px;
  margin-top: 8px;
  border-top: 1px solid #eef1f5;
}
/* 間距由 gap 控制，取消 Element Plus 相鄰按鈕的 margin，避免疊成兩倍。 */
.clr__footer .el-button{
  margin-left: 0;
}
.clr__saved{
  margin-right: auto;
  font-size: 13px;
  color: #6b7280;
}
</style>
