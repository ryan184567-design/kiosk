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
          <!-- 姓名：有留存證件時是證件姓名（一筆預約只有一份＝報到代表人），沒有時是預約填的第一位來訪者；後端 2026-12-24 起姓名為明文。
               公司端口看不到完整證件號碼與影像（後端 id-info／id-image 只開放 admin）。 -->
          <div class="rcd__name">
            {{ row.id_name || visitor.name || '—' }}
            <el-tag :type="status.type" size="small">{{ status.label }}</el-tag>
          </div>
          <div v-if="Number(row.guest_count) > 1" class="rcd__rep">{{ row.id_type || row.id_name ? '報到代表人' : '第 1 位來訪者' }}（共 {{ row.guest_count }} 人）</div>
          <div class="rcd__line"><LineIcon name="office" />{{ visitor.company_name || '—' }}</div>
          <div class="rcd__line"><LineIcon name="phone" />{{ visitor.phone || '—' }}</div>
          <div class="rcd__line"><LineIcon name="user" />{{ reasonLabel(row.visit_reason) }}</div>
        </div>
      </div>
      <dl class="rcd__list">
        <div class="rcd__item"><dt><LineIcon name="calendar-grid" />登記時間</dt><dd>{{ formatDateTime(row.created_at) }}</dd></div>
        <div class="rcd__item"><dt><LineIcon name="office" />接待樓層</dt><dd>{{ row.floor ? `${row.floor}F` : '—' }}</dd></div>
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
    </div>
    <p v-if="row && !canPrint" class="rcd__print-hint">{{ PRINT_BLOCKED_TIP }}。</p>
  </aside>
  <ExtendVisitDialog v-model="extendVisible" :row="row" />
</template>
<script setup>
/* *****************************************
File: RecordDetail.vue
Author: Callum
Date: 2026-11-19
Description: 訪客記錄頁右側的「訪客詳細資料」面板，列印由父層處理（2026-11-27 拿掉「編輯」：後端沒有修改訪客記錄的 API）。
***************************************** */
import { computed, ref, watch } from 'vue';
import { PRINT_BLOCKED_TIP, RECORD_STATUS, canPrintSlip } from '../constants';
import { formatClock, formatDate, todayString } from '../format';
import { useVisitReasons } from '../useVisitReasons';
import LineIcon from './LineIcon.vue';
import ExtendVisitDialog from './ExtendVisitDialog.vue';

const { reasonLabel } = useVisitReasons();
const props = defineProps({
  // 目前選取的訪客記錄（列表單筆資料），沒有選取時為 null。
  row: { type: Object, default: null },
});
const emit = defineEmits(['close', 'print']);
// 詳細資料顯示第一位來訪者。
const visitor = computed(() => props.row?.guests?.[0] || {});
const status = computed(() => RECORD_STATUS[props.row?.reservation_status] || { label: '—', type: 'info' });
const canPrint = computed(() => canPrintSlip(props.row));
// 延長時間：只限今天、在場中(40)的訪客(門禁卡的有效日期後端固定用今天)。
const extendVisible = ref(false);
const canExtend = computed(() => Number(props.row?.reservation_status) === 40 && !props.row?.check_out_at && props.row?.visit_date === todayString());
// 換到別筆就把延長時間視窗收起來。
watch(() => props.row?.id, () => { extendVisible.value = false; });
// '2026-11-08 15:32:00' → '2026/11/08 15:32'；沒有值（例如還沒離場）顯示 —。
function formatDateTime(value) {
  return value ? `${formatDate(value)} ${formatClock(value)}` : '—';
}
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
.rcd__rep{
  margin: -2px 0 4px;
  font-size: 12px;
  color: #6b7280;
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
.rcd__footer .el-button{
  margin-left: 0;
}
.rcd__icon{
  margin-right: 6px;
}
/* 線條圖示的外框比字型圖示寬，欄寬跟著放大。 */
.rcd__line i,.rcd__item dt i{
  width: 20px;
}
.rcd__close i{
  display: flex;
  font-size: 14px;
}
</style>
