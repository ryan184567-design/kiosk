<template>
  <el-dialog :model-value="modelValue" :before-close="confirmClose" class="evd-dialog" title="延長拜訪時間" width="380px" :close-on-press-escape="!saving" :show-close="!saving" @update:model-value="emit('update:modelValue', $event)">
    <div v-loading="loading" class="evd">
      <p v-if="loadError" class="evd__error">{{ loadError }}</p>
      <template v-else-if="currentEnd">
        <div class="evd__row">
          <span class="evd__label">目前結束時間</span>
          <span class="evd__value">{{ currentEnd }}</span>
        </div>
        <div class="evd__row">
          <span class="evd__label">延長到</span>
          <el-time-picker
            v-model="newEnd"
            class="evd__picker"
            popper-class="evd__popper"
            :fallback-placements="['top']"
            format="HH:mm"
            value-format="HH:mm"
            placeholder="請選擇時間"
            :clearable="false"
            :disabled="isDayEnd || saving"
            :disabled-hours="disabledHours"
            :disabled-minutes="disabledMinutes"
          />
        </div>
        <p class="evd__hint">{{ isDayEnd ? '已經是當天最晚時間，無法再延長。' : `只能選 ${minTime} 之後，最晚到當天 23:59；門禁卡的使用時間會一起延長。` }}</p>
      </template>
    </div>
    <template #footer>
      <el-button :disabled="saving" @click="emit('update:modelValue', false)">取消</el-button>
      <el-button type="primary" :loading="saving" :disabled="!newEnd || isDayEnd || loading" @click="handleConfirm">確定</el-button>
    </template>
  </el-dialog>
</template>
<script setup>
/* *****************************************
File: ExtendVisitDialog.vue
Author: Callum
Date: 2026-12-28
Description: 訪客記錄明細的「延長時間」視窗：讀目前的結束時間，選新的時間後呼叫 PUT /api/guest/applies/{id}/extend。
***************************************** */
// 訪客記錄 API 沒有回傳預計結束時間，所以開視窗時改讀預約單詳細資料(同一個 id)。
// 後端只檢查「結束時間不能早於開始時間」，所以「要比原本晚」「不能選已經過去的時間」由這裡把關。
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { extendReservation, fetchReservationDetail } from '../../../api/guest';
import { refreshGuestExpiring } from '../../../stores/pendingApprovals';
import { useDiscardGuard } from '../../../components/useDiscardGuard';
const props = defineProps({
  modelValue: { type: Boolean, default: false },
  // 要延長的那一筆訪客記錄。
  row: { type: Object, default: null },
});
const emit = defineEmits(['update:modelValue']);
const DAY_END = '23:59';
const DEFAULT_EXTEND_MINUTES = 60;
const pad = (n) => String(n).padStart(2, '0');
const toMinutes = (time) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3, 5));
const toTime = (minutes) => `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`;
function nowTime(){
  const date = new Date();
  return `${pad(date.getHours())}:${pad(date.getMinutes())}`;
}
const loading = ref(false);
const saving = ref(false);
const loadError = ref('');
const currentEnd = ref('');
const newEnd = ref('');
const minTime = ref(''); // 新時間必須晚於它：目前結束時間和現在時間取比較晚的那個(已超時的人延到過去沒有意義)
let target = null; // 開視窗當下的那一筆 { id, reservation_id }
const isDayEnd = computed(() => minTime.value === DAY_END);
function disabledHours(){
  const min = toMinutes(minTime.value || '00:00');
  const hour = Math.floor(min / 60);
  const count = min % 60 === 59 ? hour + 1 : hour;
  return Array.from({ length: count }, (_, i) => i);
}
function disabledMinutes(selectedHour){
  const min = toMinutes(minTime.value || '00:00');
  if(selectedHour !== Math.floor(min / 60)) return [];
  return Array.from({ length: (min % 60) + 1 }, (_, i) => i);
}
let loadSeq = 0;
async function load(){
  const seq = ++loadSeq;
  loading.value = true;
  loadError.value = '';
  currentEnd.value = '';
  newEnd.value = '';
  minTime.value = '';
  const result = await fetchReservationDetail(target.id);
  if(seq !== loadSeq) return;
  loading.value = false;
  const end = String(result.data?.visit_end_time || '').slice(0, 5);
  if(!result.ok || !end){
    loadError.value = `無法讀取目前的結束時間：${result.message || '這筆預約沒有結束時間'}`;
    return;
  }
  currentEnd.value = end;
  const now = nowTime();
  minTime.value = end > now ? end : now;
  if(!isDayEnd.value) newEnd.value = toTime(Math.min(toMinutes(minTime.value) + DEFAULT_EXTEND_MINUTES, toMinutes(DAY_END)));
}
async function handleConfirm(){
  if(saving.value || !newEnd.value) return;
  // 視窗開著放很久，選好的時間可能已經過去。
  if(newEnd.value <= currentEnd.value || newEnd.value <= nowTime()){
    ElMessage.warning('請選擇比目前結束時間和現在時間都晚的時間');
    return;
  }
  saving.value = true;
  const time = newEnd.value;
  const result = await extendReservation(target.id, time);
  saving.value = false;
  if(!result.ok){
    ElMessage.error(`延長時間失敗：${result.message}`);
    return;
  }
  ElMessage.success(`${target.reservation_id || '這筆訪客'} 的拜訪時間已延長到 ${time}`);
  emit('update:modelValue', false);
  // 鈴鐺的「已超時／即將結束」跟著更新，不用等下一分鐘。
  refreshGuestExpiring();
}
watch(() => props.modelValue, (open) => {
  if(!open || !props.row) return;
  target = { id: props.row.id, reservation_id: props.row.reservation_id };
  load();
});
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => props.modelValue, () => newEnd.value, { loading: () => loading.value, busy: () => saving.value });
</script>
<style scoped>
.evd{
  min-height: 96px;
}
.evd__row{
  display: flex;
  gap: 12px;
  align-items: center;
  padding: 6px 0;
}
.evd__label{
  flex-shrink: 0;
  width: 96px;
  color: #6b7280;
}
.evd__value{
  font-weight: 600;
  color: #111827;
}
.evd__picker.el-date-editor{
  flex: 1;
}
.evd__hint{
  margin: 8px 0 0;
  font-size: 12px;
  color: #9ca3af;
}
.evd__error{
  margin: 0;
  color: #b42318;
}
</style>
<!-- 視窗和時間下拉面板都不在這個元件的範圍內，scoped 樣式套不到，所以另開一段，只靠 .evd-dialog／.evd__popper 限定範圍。 -->
<style>
/* 全站視窗預設上下置中；這個視窗靠上放，下面才有空間讓時間下拉選單往下展開。 */
.el-overlay-dialog .el-dialog.evd-dialog:not(.is-fullscreen){
  margin-top: 8vh;
}
/* 一列 32px(Element 捲動對齊用這個值，不要改)，最多 15 列＝480px；畫面矮的時候自動縮短，選單才不會跑到旁邊。 */
.evd__popper{
  --evd-list-height: min(480px, 92vh - 200px);
}
.evd__popper .el-time-spinner__wrapper{
  max-height: var(--evd-list-height);
}
/* 上下補白讓頭尾的選項也能捲到中間：高度 ÷ 2 − 16。 */
.evd__popper .el-time-spinner__list::before,.evd__popper .el-time-spinner__list::after{
  height: calc(var(--evd-list-height) / 2 - 16px);
}
</style>
