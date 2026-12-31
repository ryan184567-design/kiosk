<template>
  <aside class="rcd">
    <div class="rcd__head">
      <h3 class="rcd__title">訪客詳細資料</h3>
      <button type="button" class="rcd__close" aria-label="關閉詳細資料" @click="emit('close')">
        <LineIcon name="cross" />
      </button>
    </div>
    <div v-if="!row" class="rcd__empty">請從左側清單選擇一筆訪客記錄，這裡會顯示詳細資料。</div>
    <template v-else>
      <div class="rcd__profile">
        <div class="rcd__profile-body">
          <!-- 姓名：有留存證件時是證件姓名(一筆預約只有一份＝報到代表人)，沒有時是預約填的第一位來訪者；後端 2026-12-24 起姓名為明文。
               證件號碼預設顯示脫敏值，按眼睛「顯示完整號碼」才呼叫 id-info 取完整號碼。
               後端紀錄：列表、打開這筆、顯示完整號碼、查看證件都會各記一筆資料查閱紀錄。 -->
          <div class="rcd__name">
            {{ displayName }}
            <el-tag :type="status.type" size="small">{{ status.label }}</el-tag>
          </div>
          <div v-if="Number(row.guest_count) > 1" class="rcd__rep">{{ hasIdDocument ? '報到代表人' : '第 1 位來訪者' }}(共 {{ row.guest_count }} 人)</div>
          <!-- 報到時的姓名比對(後端比對訪客機報到時送的姓名是否在預約的來訪者名單)；尚未比對時不顯示。不符仍可報到，這裡只提醒。 -->
          <div v-if="nameCheck" class="rcd__line" :class="nameCheck.className">
            <i class="fa-solid" :class="nameCheck.icon" aria-hidden="true"></i>{{ nameCheck.label }}
          </div>
          <div class="rcd__line">
            <LineIcon name="id-card" />
            <span v-if="idTypeLabel" class="rcd__id-type">{{ idTypeLabel }}</span>{{ displayIdNumber }}
          </div>
          <div class="rcd__id-actions">
            <!-- 讀取中的轉圈圈換掉按鈕自己的圖示，不用 Element 預設塞在文字前面的那顆(空的 #loading 插槽就是不要它)，
                 不然按下去按鈕會多出一截寬度，文字與旁邊的按鈕被推開，讀完又縮回來。 -->
            <el-button type="primary" link size="small" :disabled="!hasIdDocument" :loading="revealing" @click="toggleReveal">
              <template #loading></template>
              <LineIcon :name="revealing ? 'refresh' : revealed ? 'eye-off' : 'eye'" class="rcd__icon" :class="{ 'rcd__spin': revealing }" />{{ revealed ? '隱藏完整號碼' : '顯示完整號碼' }}
            </el-button>
            <el-button type="primary" link size="small" :disabled="!row.has_id_image" :loading="loadingIdCard" @click="handleViewIdCard">
              <template #loading></template>
              <el-icon class="rcd__icon" :class="{ 'is-loading': loadingIdCard }"><Loading v-if="loadingIdCard" /><Picture v-else /></el-icon>檢視證件
            </el-button>
          </div>
          <div class="rcd__line"><LineIcon name="office" />{{ visitor.company_name || '—' }}</div>
          <div class="rcd__line"><LineIcon name="phone" />{{ visitor.phone || '—' }}</div>
          <div class="rcd__line"><LineIcon name="user" />{{ reasonLabel(row.visit_reason) }}</div>
        </div>
      </div>
      <dl class="rcd__list">
        <div class="rcd__item"><dt><LineIcon name="calendar-grid" />登記時間</dt><dd>{{ formatDateTime(row.created_at) }}</dd></div>
        <div class="rcd__item"><dt><LineIcon name="office" />接待樓層</dt><dd>{{ row.floor ? `${row.floor}F` : '—' }}</dd></div>
        <!-- 卡號只有詳細資料 API 有。 -->
        <div v-if="row.access_card_no !== undefined" class="rcd__item">
          <dt><LineIcon name="id-card" />門禁卡號</dt>
          <dd>{{ row.access_card_no || '—' }}</dd>
        </div>
        <div class="rcd__item"><dt><LineIcon name="login" />進場時間</dt><dd>{{ formatDateTime(row.check_in_at) }}</dd></div>
        <div class="rcd__item"><dt><LineIcon name="login" />離場時間</dt><dd>{{ formatDateTime(row.check_out_at) }}</dd></div>
        <div class="rcd__item"><dt><LineIcon name="car" />車牌號碼</dt><dd>{{ visitor.plate_number || '—' }}</dd></div>
        <div class="rcd__item"><dt><LineIcon name="note" />備註</dt><dd>{{ row.remark || '—' }}</dd></div>
        <div v-if="row.health_declared !== undefined" class="rcd__item">
          <dt><LineIcon name="file-text" />健康聲明</dt>
          <dd>
            <span v-if="row.health_declared" class="rcd__agree"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>已同意</span>
            <span v-else>未同意</span>
          </dd>
        </div>
      </dl>
    </template>
    <div class="rcd__footer">
      <el-button :disabled="!canPrint" @click="emit('print')">
        <LineIcon name="print" class="rcd__icon" />列印訪客單
      </el-button>
      <el-button :disabled="!canExtend" @click="extendVisible = true">
        <LineIcon name="hourglass" class="rcd__icon" />延長時間
      </el-button>
      <el-button :disabled="!canLeave" :loading="leaving" @click="emit('leave', row)">
        <template #loading></template>
        <LineIcon :name="leaving ? 'refresh' : 'logout'" class="rcd__icon" :class="{ 'rcd__spin': leaving }" />離場
      </el-button>
    </div>
    <p v-if="row && !canPrint" class="rcd__print-hint">{{ PRINT_BLOCKED_TIP }}。</p>
  </aside>
  <ExtendVisitDialog v-model="extendVisible" :row="row" />
  <el-dialog v-model="idCardVisible" title="訪客證件" width="650px" :close-on-click-modal="true" destroy-on-close>
    <div class="id-card-preview">
      <img v-if="idCardImage" :src="idCardImage" alt="訪客證件" />
    </div>
  </el-dialog>
</template>
<script setup>
/* *****************************************
File: RecordDetail.vue
Author: Callum
Date: 2026-11-19
Description: 訪客記錄頁右側的「訪客詳細資料」面板，列印由父層處理(2026-11-27 拿掉「編輯」：後端沒有修改訪客記錄的 API)。
***************************************** */
import { computed, watch, ref } from 'vue';
import { PRINT_BLOCKED_TIP, RECORD_STATUS, canPrintSlip } from '../constants';
import { ElMessage } from 'element-plus';
import { formatClock, formatDate, todayString } from '../format';
import { useVisitReasons } from '../useVisitReasons';
import LineIcon from './LineIcon.vue';
import ExtendVisitDialog from './ExtendVisitDialog.vue';
import { Loading, Picture } from '@element-plus/icons-vue';
import { fetchVisitRecordDetailIdCard, fetchVisitRecordDetailNameId } from '../../../api/guest';
const { reasonLabel } = useVisitReasons();
const props = defineProps({
  // 目前選取的訪客記錄(列表單筆資料)，沒有選取時為 null。
  row: { type: Object, default: null },
  leaving: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'print', 'leave']);
// 公司、電話、車牌顯示第一位來訪者。
const visitor = computed(() => props.row?.guests?.[0] || {});
const status = computed(() => RECORD_STATUS[props.row?.reservation_status] || { label: '—', type: 'info' });
const canPrint = computed(() => canPrintSlip(props.row));
// check_guest_name：0 未確認(還沒報到或舊資料)、1 符合、2 不符合。
const NAME_CHECKS = {
  1: { label: '報到姓名與預約名單相符', icon: 'fa-circle-check', className: 'rcd__check--ok' },
  2: { label: '報到姓名與預約名單不符', icon: 'fa-triangle-exclamation', className: 'rcd__check--fail' },
};
const nameCheck = computed(() => NAME_CHECKS[Number(props.row?.check_guest_name)] || null);
// ── 證件資料 ──
// 後端訪客記錄 API：id_type(twid 身分證／insurance 健保卡／passport 護照)、id_name(證件姓名，明文)、
// id_number_masked(身分證、健保卡脫敏值)、passport_number_masked(護照脫敏值)、has_id_image；沒有留存時都是 null。
const ID_TYPE_LABELS = { twid: '身分證', insurance: '健保卡', passport: '護照' };
const revealed = ref(null); // id-info 回來的完整資料 { guest_id_type, guest_id_number, passport_number, ... }；null＝號碼顯示脫敏值
const revealingId = ref(null); // 正在讀完整資料的那一筆 id；換到別筆時那一筆的按鈕不顯示讀取中
const revealing = computed(() => revealingId.value !== null && revealingId.value === props.row?.id);
const hasIdDocument = computed(() => Boolean(props.row?.id_type || props.row?.id_name));
const idType = computed(() => revealed.value?.guest_id_type || props.row?.id_type || null);
const idTypeLabel = computed(() => ID_TYPE_LABELS[idType.value] || '');
const displayName = computed(() => props.row?.id_name || visitor.value.name || '—');
const displayIdNumber = computed(() => {
  const passport = idType.value === 'passport';
  if(revealed.value) return (passport ? revealed.value.passport_number : revealed.value.guest_id_number) || '—';
  return (passport ? props.row?.passport_number_masked : props.row?.id_number_masked) || '—';
});
// 例外離場(沒有入場紀錄，給訪客機離線時報到的訪客用)只限來訪日期是今天以前的；未來的預約不可能已經到場。
const isFutureVisit = computed(() => Boolean(props.row) && !props.row.check_in_at && Boolean(props.row.visit_date) && props.row.visit_date > todayString());
// 已選取且尚未離場才可按離場。
const canLeave = computed(() => Boolean(props.row) && !props.row?.check_out_at && ![50, 60, 70].includes(Number(props.row?.reservation_status)) && !isFutureVisit.value);
// 延長時間：只限今天、在場中(40)的訪客(門禁卡的有效日期後端固定用今天)。
const extendVisible = ref(false);
const canExtend = computed(() => Number(props.row?.reservation_status) === 40 && !props.row?.check_out_at && props.row?.visit_date === todayString());
// '2026-11-08 15:32:00' → '2026/11/08 15:32'；沒有值(例如還沒離場)顯示 —。
function formatDateTime(value){
  return value ? `${formatDate(value)} ${formatClock(value)}` : '—';
}
const idCardVisible = ref(false);
const idCardImage = ref('');
const loadingIdCard = ref(false);
async function handleViewIdCard(){
  const id = props.row?.id;
  if(!id || loadingIdCard.value)return;
  loadingIdCard.value = true;
  try{
    const result = await fetchVisitRecordDetailIdCard(id);
    if(props.row?.id !== id)return;
    if(!result.ok){
      ElMessage.error(result.message || '證件讀取失敗');
      return;
    }
    const data = result.data;
    if(!data?.image_base64){
      ElMessage.warning('目前沒有證件照片');
      return;
    }
    idCardImage.value = `data:${data.mime};base64,${data.image_base64}`;
    idCardVisible.value = true;
  }catch(error){
    ElMessage.error('證件讀取失敗');
  }finally{
    loadingIdCard.value = false;
  }
}
// 按眼睛「顯示完整號碼」才呼叫 id-info(後端每按一次記一筆查閱紀錄)；「隱藏完整號碼」只換回脫敏值，不呼叫 API。
// 沒有留存證件時按鈕停用，不會多記「查無資料」；回應回來時若已換到別筆就丟掉。
async function toggleReveal(){
  if(revealed.value){
    revealed.value = null;
    return;
  }
  const id = props.row?.id;
  if(!id || revealing.value)return;
  revealingId.value = id;
  const result = await fetchVisitRecordDetailNameId(id);
  if(revealingId.value === id)revealingId.value = null;
  if(props.row?.id !== id)return;
  if(!result.ok){
    ElMessage.error(`無法讀取完整資料：${result.message}`);
    return;
  }
  revealed.value = result.data;
}
// 換到別筆就回到脫敏值(完整資料只顯示在按下的那一筆)，也收起證件影像。
watch(
  () => props.row?.id,
  () => {
    revealed.value = null;
    idCardVisible.value = false;
    idCardImage.value = '';
    extendVisible.value = false;
  },
);
</script>
<style scoped>
.rcd{
  display: flex;
  flex-direction: column;
  padding: 18px 20px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
}
.rcd__head{
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 14px;
}
.rcd__title{
  display: flex;
  gap: 10px;
  align-items: center;
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: #1f2937;
}
/* 標題左側的藍色直條，對應設計稿。 */
.rcd__title::before{
  width: 4px;
  height: 16px;
  content: '';
  background: var(--el-color-primary);
  border-radius: 2px;
}
.rcd__close{
  padding: 4px 6px;
  font-size: 18px;
  color: #6b7280;
  cursor: pointer;
  background: transparent;
  border: 0;
}
.rcd__close:hover{
  color: #1f2937;
}
.rcd__empty{
  padding: 32px 8px;
  font-size: 14px;
  line-height: 1.7;
  color: #6b7280;
  text-align: center;
}
.rcd__profile{
  display: flex;
  gap: 14px;
  padding-bottom: 14px;
  border-bottom: 1px solid #f0f1f3;
}
.rcd__profile-body{
  min-width: 0;
}
.rcd__name{
  display: flex;
  gap: 8px;
  align-items: center;
  margin-bottom: 6px;
  font-size: 18px;
  font-weight: 700;
  color: #111827;
}
.rcd__line{
  display: flex;
  gap: 8px;
  align-items: center;
  padding: 2px 0;
  font-size: 14px;
  color: #374151;
}
.rcd__line i{
  width: 16px;
  color: #6b7280;
  text-align: center;
}
.rcd__list{
  margin: 0;
}
.rcd__item{
  display: flex;
  gap: 12px;
  padding: 9px 0;
  font-size: 14px;
  border-bottom: 1px solid #f0f1f3;
}
.rcd__item dt{
  display: flex;
  flex-shrink: 0;
  gap: 8px;
  align-items: center;
  width: 104px;
  color: #6b7280;
}
.rcd__item dt i{
  width: 16px;
  text-align: center;
}
.rcd__item dd{
  min-width: 0;
  margin: 0;
  color: #1f2937;
  word-break: break-all;
}
.rcd__agree{
  color: #16a34a;
}
.rcd__agree i{
  margin-right: 6px;
}
/* 姓名比對結果：相符綠色、不符紅色(圖示同色，蓋掉 .rcd__line i 的灰色)。 */
.rcd__check--ok,.rcd__check--ok i{
  color: #16a34a;
}
.rcd__check--fail,.rcd__check--fail i{
  color: #dc2626;
}
.rcd__print-hint{
  margin: 8px 0 0;
  font-size: 12px;
  color: #9ca3af;
}
.rcd__footer{
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  padding-top: 14px;
  margin-top: auto;
}
/* 三顆按鈕要擠進 340px 的面板：平分寬度、縮小左右內距，拿掉 Element Plus 相鄰按鈕的左邊距(間距用 gap)。 */
.rcd__footer .el-button{
  flex: 1 1 auto;
  padding-right: 8px;
  padding-left: 8px;
  margin-left: 0;
}
.rcd__icon{
  margin-right: 6px;
}
/* 讀取中：圖示原地轉圈(rotating 是 Element Plus 的轉圈動畫)。 */
.rcd__spin{
  animation: rotating 2s linear infinite;
}
/* 線條圖示的外框比字型圖示寬，欄寬跟著放大。 */
.rcd__line i,.rcd__item dt i{
  width: 20px;
}
.rcd__close i{
  display: flex;
  font-size: 14px;
}
.rcd__rep{
  margin: -2px 0 4px;
  font-size: 12px;
  color: #6b7280;
}
.rcd__id-type{
  padding: 0 6px;
  font-size: 12px;
  line-height: 18px;
  color: #4b5563;
  background: #f3f4f6;
  border-radius: 4px;
}
.rcd__id-actions{
  display: flex;
  gap: 4px;
  align-items: center;
  margin: 2px 0 0 28px;
}
.rcd__id-actions .el-button + .el-button{
  margin-left: 8px;
}
</style>