<template>
  <aside class="rcd">
    <div class="rcd__head">
      <h3 class="rcd__title">訪客詳細資料</h3>
      <button type="button" class="rcd__close" aria-label="關閉詳細資料" @click="emit('close')">
        <LineIcon name="cross" />
      </button>
    </div>
    <div v-if="!row" class="rcd__empty">請從左側列表選擇一筆訪客記錄，這裡會顯示詳細資料。</div>
    <template v-else>
      <div class="rcd__profile">
        <div class="rcd__profile-body">
          <div class="rcd__name">
            {{ visitor.guest_name  || '—' }}
            <el-tag :type="status.type" size="small">{{ status.label }}</el-tag>
            <el-button type="primary" link size="small" :disabled="!row" :loading="loadingIdCard" @click="handleViewIdCard" >
              <el-icon><Picture /></el-icon>
              查看證件
            </el-button>
          </div>
          <div class="rcd__line"><LineIcon name="id-card" />
            {{
                visitor.guest_id_type === 'passport'
                ? visitor.passport_number || '—'
                : visitor.guest_id_number || '—'
            }}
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
      <el-button :disabled="!row" @click="emit('print')">
        <LineIcon name="print" class="rcd__icon" />列印訪客單
      </el-button>
      <el-button :disabled="!canLeave" :loading="leaving" @click="emit('leave', row)">
        <LineIcon name="logout" class="rcd__icon" />離場
      </el-button>
    </div>
  </aside>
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
Description: 訪客記錄頁右側的「訪客詳細資料」面板，列印由父層處理（2026-11-27 拿掉「編輯」：後端沒有修改訪客記錄的 API）。
***************************************** */
import { computed, watch, ref } from 'vue';
import { RECORD_STATUS } from '../constants';
import { ElMessage } from 'element-plus';
import { formatClock, formatDate } from '../format';
import { useVisitReasons } from '../useVisitReasons';
import LineIcon from './LineIcon.vue';
import { Picture } from '@element-plus/icons-vue';
import { fetchVisitRecordDetailIdCard } from '../../../api/guest';
import { fetchVisitRecordDetailNameId } from '../../../api/guest';

const { reasonLabel } = useVisitReasons();
const props = defineProps({
  // 目前選取的訪客記錄（列表單筆資料），沒有選取時為 null。
  row: { type: Object, default: null },
  leaving: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'print', 'leave']);
// 詳細資料顯示第一位來訪者。
const nameId = ref({});
const visitor = computed(() => {
  const original = props.row?.guests?.[0] || {};

  return {
    ...original,
    ...nameId.value,
  };
});
// const visitor = computed(() => props.row?.guests?.[0] || {});
const status = computed(() => RECORD_STATUS[props.row?.reservation_status] || { label: '—', type: 'info' });
// 已選取且尚未離場時才可按離場（若你的業務規則是「在場中」才可離場，可再依 status 調整）。
const canLeave = computed(() => Boolean(props.row) && !props.row?.check_out_at && ![50, 60, 70].includes(Number(props.row?.reservation_status)));
// '2026-11-08 15:32:00' → '2026/11/08 15:32'；沒有值（例如還沒離場）顯示 —。
function formatDateTime(value) {
  return value ? `${formatDate(value)} ${formatClock(value)}` : '—';
}

const idCardVisible = ref(false);
const idCardImage = ref('');
const loadingIdCard = ref(false);
async function handleViewIdCard() {
  if (!props.row?.id || loadingIdCard.value) return;

  loadingIdCard.value = true;

  try {
    const result = await fetchVisitRecordDetailIdCard(props.row.id);

    if (!result.ok) {
      ElMessage.error(result.message || '證件讀取失敗');
      return;
    }

    const data = result.data;

    if (!data?.image_base64) {
      ElMessage.warning('目前沒有證件照片');
      return;
    }

    idCardImage.value = `data:${data.mime};base64,${data.image_base64}`;
    idCardVisible.value = true;

  } catch (error) {
    ElMessage.error('證件讀取失敗');
  } finally {
    loadingIdCard.value = false;
  }
}

watch(
  () => props.row?.id,
  async (id) => {
    nameId.value = {};

    if (!id) return;

    try {
      const result = await fetchVisitRecordDetailNameId(id);

      if (!result.ok) return;

      const data = result.data;

      nameId.value = {
        ...(data?.guest_name ? { guest_name: data.guest_name } : {}),
        ...(data?.guest_id_type ? { guest_id_type: data.guest_id_type } : {}),
        ...(data?.guest_id_number ? { guest_id_number: data.guest_id_number } : {}),
        ...(data?.passport_number ? { passport_number: data.passport_number } : {}),
      };
    } catch (error) {
      console.error('讀取訪客姓名與身分證號失敗：', error);
    }
  },
  { immediate: true }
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
.rcd__footer{
  display: flex;
  gap: 8px;
  justify-content: flex-end;
  padding-top: 14px;
  margin-top: auto;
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
.rcd__name {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.rcd__name-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}
</style>
