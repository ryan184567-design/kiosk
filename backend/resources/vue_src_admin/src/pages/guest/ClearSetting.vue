<template>
  <div class="clr">
    <LoadErrorAlert v-if="loadError" class="clr__notice" :message="loadError" @retry="load" />
    <section v-loading="loading" class="clr__card">
      <h2 class="clr__title">訪客資料定期清除</h2>
      <p class="clr__note">
        <i class="fa-solid fa-circle-info clr__icon" aria-hidden="true"></i>系統每天凌晨01:00會自動清除超過保留時間的預約單與訪客資料，以拜訪日期為準。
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
          <span class="clr__summary">拜訪日期在{{ cutoffText }}以前的資料</span>
        </el-form-item>
      </el-form>
      <footer class="clr__footer">
        <span v-if="savedAt" class="clr__saved">最後儲存：{{ savedAt }}</span>
        <el-button :disabled="!dirty || saving" @click="reset">重設</el-button>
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
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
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
// 跟後端清除指令同一套算法：今天往前推N日／月／年，早於該日的才會被清掉。
const cutoffText = computed(() => {
  const value = Number(form.time_value);
  if(!Number.isInteger(value) || value < 1) return '—';
  const d = new Date();
  d.setHours(0, 0, 0, 0);
  if(form.time_type === 1) d.setMonth(d.getMonth() - value);
  else if(form.time_type === 2) d.setFullYear(d.getFullYear() - value);
  else d.setDate(d.getDate() - value);
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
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
async function handleSave(){
  if(!loaded.value || saving.value || !dirty.value) return;
  const valid = await formRef.value.validate().catch(() => false);
  if(!valid) return;
  try{
    await ElMessageBox.confirm(
      `之後拜訪日期在 ${cutoffText.value} 以前的資料，會在每天凌晨 01:00 被清除。確定要儲存嗎？`,
      '儲存資料清除設定',
      { type: 'warning', confirmButtonText: '儲存', cancelButtonText: '取消' },
    );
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
  font-size: 14px;
  color: #374151;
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
.clr__saved{
  margin-right: auto;
  font-size: 13px;
  color: #6b7280;
}
</style>
