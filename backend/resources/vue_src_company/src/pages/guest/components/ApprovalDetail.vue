<template>
  <aside class="apd">
    <h3 class="apd__title">
      <LineIcon name="document" class="apd__glyph" />
      預約申請詳細資料
    </h3>
    <div v-if="!row" class="apd__empty">請從左側清單選擇一筆預約，這裡會顯示詳細資料。</div>
    <template v-else>
      <section class="apd__section">
        <h4 class="apd__heading">
          <LineIcon name="person" class="apd__glyph" />
          訪客資料
        </h4>
        <dl class="apd__list">
          <div class="apd__item"><dt>訪客姓名</dt><dd>{{ visitor.name || '—' }}</dd></div>
          <div class="apd__item"><dt>訪客公司</dt><dd>{{ visitor.company_name || '—' }}</dd></div>
          <div class="apd__item"><dt>職稱</dt><dd>{{ visitor.title || '—' }}</dd></div>
          <div class="apd__item"><dt>手機號碼</dt><dd>{{ visitor.phone || '—' }}</dd></div>
          <div class="apd__item"><dt>Email</dt><dd>{{ visitor.email || '—' }}</dd></div>
        </dl>
        <p v-if="extraCount > 0" class="apd__more">另有 {{ extraCount }} 位同行來訪者</p>
      </section>
      <section class="apd__section">
        <h4 class="apd__heading">
          <LineIcon name="agenda" class="apd__glyph" />
          來訪資訊
        </h4>
        <dl class="apd__list">
          <div class="apd__item"><dt>預約單號</dt><dd class="apd__link"><CopyableNo v-if="row.reservation_id" :value="row.reservation_id" /></dd></div>
          <div class="apd__item"><dt>來訪日期</dt><dd>{{ formatDateWithWeekday(row.visit_date) }}</dd></div>
          <div class="apd__item"><dt>來訪時間</dt><dd>{{ row.visit_start_time }} – {{ row.visit_end_time }}</dd></div>
          <div class="apd__item"><dt>來訪事由</dt><dd>{{ reasonLabel(row.visit_reason) }}</dd></div>
          <div class="apd__item"><dt>來訪人數</dt><dd>{{ row.guest_count }} 人</dd></div>
          <div class="apd__item"><dt>受訪人</dt><dd>{{ row.host_name }}</dd></div>
          <div class="apd__item"><dt>受訪公司</dt><dd>{{ row.company_name }}</dd></div>
          <div class="apd__item"><dt>受訪樓層</dt><dd>{{ row.floor ? `${row.floor} 樓` : '—' }}</dd></div>
        </dl>
      </section>
      <section class="apd__section">
        <h4 class="apd__heading">
          <LineIcon name="chat" class="apd__glyph" />
          備註
        </h4>
        <div class="apd__remark">{{ row.remark || '無' }}</div>
      </section>
    </template>
    <div class="apd__footer">
      <el-button @click="emit('back')">返回清單</el-button>
      <el-button type="danger" plain :disabled="!canReview" :loading="busy" @click="emit('reject')">
        <LineIcon name="cross" class="apd__icon" />拒絕
      </el-button>
      <el-button type="primary" :disabled="!canReview" :loading="busy" @click="emit('approve')">
        <LineIcon name="check" class="apd__icon" />核准
      </el-button>
    </div>
  </aside>
</template>
<script setup>
/* *****************************************
File: ApprovalDetail.vue
Author: Callum
Date: 2026-11-19
Description: 訪客審核頁右側的「預約申請詳細資料」面板，核准／拒絕由父層處理。
***************************************** */
import { computed } from 'vue';
import CopyableNo from '../../../components/CopyableNo.vue';
import { PENDING_STATUSES } from '../constants';
import { formatDateWithWeekday } from '../format';
import { useVisitReasons } from '../useVisitReasons';
import LineIcon from './LineIcon.vue';

const { reasonLabel } = useVisitReasons();
const props = defineProps({
  // 目前選取的預約（列表單筆資料），沒有選取時為 null。
  row: { type: Object, default: null },
  busy: { type: Boolean, default: false },
});
const emit = defineEmits(['back', 'approve', 'reject']);
// 詳細資料只顯示第一位來訪者，同行的其他人以「另有 N 位」提示。
const visitor = computed(() => props.row?.guests?.[0] || {});
const extraCount = computed(() => Math.max((props.row?.guests?.length || 0) - 1, 0));
// 只有待審核的預約可以核准或拒絕。
const canReview = computed(() => Boolean(props.row) && PENDING_STATUSES.includes(props.row.reservation_status));
</script>
<style scoped>
.apd{
  display: flex;
  flex-direction: column;
  padding: 18px 20px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
}
.apd__title{
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 14px;
  font-size: 16px;
  font-weight: 600;
  color: #1f2937;
}
/* 區塊標題圖示：LineIcon 實際大小是字級的 1.5 倍（24px）。 */
.apd__glyph{
  flex-shrink: 0;
  font-size: 16px;
  color: var(--el-color-primary);
}
.apd__empty{
  padding: 32px 8px;
  font-size: 14px;
  line-height: 1.7;
  color: #6b7280;
  text-align: center;
}
.apd__section{
  padding: 14px 0;
  border-top: 1px solid #f0f1f3;
}
.apd__heading{
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 10px;
  font-size: 15px;
  font-weight: 600;
  color: #1f2937;
}
.apd__list{
  flex: 1;
  min-width: 0;
  margin: 0;
}
.apd__item{
  display: flex;
  gap: 12px;
  padding: 4px 0;
  font-size: 14px;
}
.apd__item dt{
  flex-shrink: 0;
  width: 72px;
  color: #6b7280;
}
.apd__item dd{
  min-width: 0;
  margin: 0;
  color: #1f2937;
  word-break: break-all;
}
/* 要比 .apd__item dd 的選擇器權重高，否則藍色會被蓋掉。 */
.apd__item dd.apd__link{
  color: var(--el-color-primary);
}
.apd__more{
  margin: 6px 0 0;
  font-size: 13px;
  color: #6b7280;
}
.apd__remark{
  min-height: 56px;
  padding: 10px 12px;
  font-size: 14px;
  line-height: 1.6;
  color: #374151;
  background: #f5f7fb;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
}
.apd__footer{
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  padding-top: 14px;
  margin-top: auto;
  border-top: 1px solid #f0f1f3;
}
.apd__icon{
  margin-right: 4px;
  font-size: 14px;
}
</style>
