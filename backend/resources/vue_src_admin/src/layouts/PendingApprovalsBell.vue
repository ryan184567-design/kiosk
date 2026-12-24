<template>
  <el-popover
    ref="popoverRef"
    trigger="click"
    placement="bottom-end"
    width="auto"
    popper-class="bell-pop"
    transition="bell-unfold"
    :hide-after="0"
    @before-enter="handleOpen"
    @after-leave="open = false"
  >
    <template #reference>
      <!-- 按鈕外觀沿用 AdminLayout 的 .layout__icon-btn、.layout__badge(那邊是全域樣式)。 -->
      <button type="button" class="layout__icon-btn layout__bell" :aria-label="buttonLabel" :title="buttonLabel" aria-haspopup="dialog" :aria-expanded="open">
        <LineIcon name="bell-fill" />
        <span v-if="enabled && notificationCount > 0" class="layout__badge">{{ badge }}</span>
      </button>
    </template>
    <div class="bell" role="dialog" aria-label="通知中心">
      <div class="bell__head">
        <span class="bell__title">{{ enabled ? '通知中心' : '通知' }}</span>
        <span v-if="enabled && notificationTotal > 0" class="bell__count">
          共 {{ notificationTotal }} 筆
        </span>
      </div>
      <div v-loading="loading" class="bell__body">
        <p v-if="!enabled" class="bell__empty">目前沒有通知</p>
        <p v-else-if="error" class="bell__error">
          <span>{{ error }}</span>
          <el-button link type="primary" @click="load">重試</el-button>
        </p>
          <template v-else-if="loaded">
            <!-- 在場中的訪客：先列「已超時」，再列「時間即將結束」 -->
            <template v-for="group in timeGroups" :key="group.key">
              <div class="bell__section">
                <span>{{ group.title }}</span>
                <span>{{ group.items.length }} 筆</span>
              </div>
              <ul class="bell__list">
                <li v-for="item in group.items" :key="`${group.key}-${item.id}`">
                  <button type="button" class="bell__item" @click="openExpiringItem(item)">
                    <span class="bell__mark" :class="group.markClass">
                      <i :class="group.icon" aria-hidden="true"></i>
                    </span>
                    <span class="bell__text">
                      <span class="bell__line">
                        <span class="bell__name">{{ guestName(item) }}</span>
                        <span class="bell__host">→ {{ hostName(item) }}</span>
                      </span>
                      <span class="bell__line bell__meta">
                        <span>預計 {{ item.visit_end_time || '—' }} 離場</span>
                        <span class="bell__ago" :class="group.agoClass">{{ group.describe(item) }}</span>
                      </span>
                    </span>
                  </button>
                </li>
              </ul>
            </template>

          <!-- 待審核預約 -->
          <template v-if="items.length">
            <div class="bell__section">
              <span>待審核預約</span>
              <span>{{ total }} 筆</span>
            </div>
            <ul class="bell__list">
              <li v-for="item in items" :key="item.id">
                <button type="button" class="bell__item" @click="openItem(item)">
                  <span class="bell__mark" :class="{ 'bell__mark--edit': isEdited(item) }" >
                    <i :class="isEdited(item) ? 'fa-regular fa-pen-to-square' : 'fa-regular fa-hourglass-half'"></i>
                  </span>
                  <span class="bell__text">
                    <span class="bell__line">
                      <span class="bell__name">{{ guestName(item) }}</span>
                      <span class="bell__host">→ {{ hostName(item) }}</span>
                      <el-tag v-if="isEdited(item)" size="small" type="warning" class="bell__tag" >
                        修改待審核
                      </el-tag>
                    </span>
                    <span class="bell__line bell__meta">
                      <span>來訪 {{ formatVisitSlot(item) }}</span>
                      <span class="bell__ago" :title="`申請時間 ${formatDate(item.created_at)} ${formatClock(item.created_at)}`" >
                        {{ formatTimeAgo(item.created_at) }}
                      </span>
                    </span>
                  </span>
                </button>
              </li>
            </ul>
            </template>
            <!-- 沒有任何通知 -->
            <p v-if="!items.length && !expiringItems.length" class="bell__empty" >
              <i class="fa-regular fa-circle-check bell__empty-icon"></i>目前沒有通知
            </p>
          </template>
        </div>
    </div>
  </el-popover>
</template>
<script setup>
/* *****************************************
File: PendingApprovalsBell.vue
Author: Callum
Date: 2026-11-26
Description: 右上角的通知鈴鐺：紅色數字是「訪客已超時」「訪客時間即將結束」「待審核預約」的筆數總和；點了展開清單，點一筆前往訪客記錄或訪客審核。
***************************************** */
// 已超時／時間即將結束：後端回的是今天在場中、預計離場時間在系統設定的提醒分鐘數內(預設 10)或已經過了的訪客，前端再用現在時間分成兩區。
// 點一筆＝前往訪客記錄並選取它(網址帶 ?id=…，處理見 VisitRecords 的 takeRouteRequest)。
// 面板底部原本的「查看全部待審核」已拿掉(Callum 2026-12-24)：通知種類變多，只放待審核的入口會讓人誤會；待審核要看全部請走側邊欄。
// 鈴鐺的數字是「還沒處理的筆數」(審核完才會變少)，不是「還沒看過的通知」：後端沒有通知資料表，也沒有已讀／未讀的 API。
// 面板每次打開才查(不跟著每分鐘的數字一起查)，只顯示申請時間最新的 MAX_ITEMS 筆(面板沒有捲軸，高度隨筆數增加)；面板裡不放核准／拒絕，審核要到審核頁看完整資料。
// 點一筆＝前往審核頁並選取它(網址帶 ?tab=pending&id=…，審核頁的處理見 ApprovalList 的 takeRouteRequest)。
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { fetchApprovalList, fetchGuestBell } from '../api/guest';
import { PENDING_STATUSES } from '../pages/guest/constants';
import { formatClock, formatDate, formatTimeAgo, formatVisitSlot } from '../pages/guest/format';
import { pendingApprovals, guestExpiring, setPendingApprovals } from '../stores/pendingApprovals';
import LineIcon from '../pages/guest/components/LineIcon.vue';
const props = defineProps({
  // 選單裡有沒有「訪客審核」(沒有權限或模組未開通就沒有)；沒有時面板只顯示「目前沒有通知」。
  enabled: { type: Boolean, default: false },
  // 訪客審核頁的路徑(對應後端 module.json 的選單 path)。
  approvalsPath: { type: String, required: true },
});
const MAX_ITEMS = 10;
const EDITED_STATUS = 1; // 修改待審核
const router = useRouter();
const popoverRef = ref(null);
const open = ref(false);
// 訪客到訪時間即將到期通知
const expiringItems = guestExpiring;
const items = ref([]);
const total = ref(0);
const loading = ref(false);
const loaded = ref(false);
const error = ref('');
// const badge = computed(() => (pendingApprovals.value > 99 ? '99+' : String(pendingApprovals.value)));
const notificationCount = computed(() => {
  return pendingApprovals.value + expiringItems.value.length;
});

const notificationTotal = computed(() => {
  return total.value + expiringItems.value.length;
});

const badge = computed(() => (
  notificationCount.value > 99
    ? '99+'
    : String(notificationCount.value)
));
// 分「已超時／即將結束」用的現在時間：打開面板、清單每分鐘更新時跟著更新，「還剩／已超過幾分鐘」才不會停在舊的時間。
const now = ref(Date.now());
watch(expiringItems, () => { now.value = Date.now(); });
// 預計離場的時間點(毫秒)。visit_date 是 'YYYY-MM-DD'、visit_end_time 是 'HH:mm'，當本地時間解析；讀不懂回 NaN。
function endTimeOf(item){
  return new Date(`${item.visit_date}T${String(item.visit_end_time ?? '').slice(0, 5)}:00`).getTime();
}
function describeRemaining(item){
  const ms = endTimeOf(item) - now.value;
  return Number.isNaN(ms) ? '' : `還剩 ${Math.max(1, Math.ceil(ms / 60000))} 分鐘`;
}
function describeOverdue(item){
  const minutes = Math.floor((now.value - endTimeOf(item)) / 60000);
  if(Number.isNaN(minutes)) return '';
  if(minutes < 1) return '剛超過';
  if(minutes < 60) return `已超過 ${minutes} 分鐘`;
  const rest = minutes % 60;
  return `已超過 ${Math.floor(minutes / 60)} 小時${rest ? ` ${rest} 分鐘` : ''}`;
}
// 依預計離場時間由早到晚排：已超時最久的、最快要結束的排最上面。讀不懂時間的歸在「即將結束」(後端已經篩過，不會漏掉)。
const sortedExpiring = computed(() => [...expiringItems.value].sort((a, b) => (endTimeOf(a) || 0) - (endTimeOf(b) || 0)));
const overdueItems = computed(() => sortedExpiring.value.filter((item) => endTimeOf(item) <= now.value));
const endingItems = computed(() => sortedExpiring.value.filter((item) => !(endTimeOf(item) <= now.value)));
// 沒有資料的那一區不顯示。
const timeGroups = computed(() => [
  { key: 'overdue', title: '訪客已超時', items: overdueItems.value, icon: 'fa-solid fa-circle-exclamation', markClass: 'bell__mark--overdue', agoClass: 'bell__ago--overdue', describe: describeOverdue },
  { key: 'ending', title: '訪客時間即將結束', items: endingItems.value, icon: 'fa-regular fa-clock', markClass: 'bell__mark--expiring', agoClass: '', describe: describeRemaining },
].filter((group) => group.items.length > 0));
// 滑鼠移上去的提示要跟紅色數字對得起來：每種通知都列出來。
const buttonLabel = computed(() => {
  if(!props.enabled) return '通知';
  const parts = [];
  if(overdueItems.value.length > 0) parts.push(`${overdueItems.value.length} 筆訪客已超時`);
  if(endingItems.value.length > 0) parts.push(`${endingItems.value.length} 筆訪客時間即將結束`);
  if(pendingApprovals.value > 0) parts.push(`${pendingApprovals.value} 筆待審核預約`);
  return parts.length ? `${parts.join('、')}，點選查看` : '通知中心';
});
function isEdited(item){
  return item.reservation_status === EDITED_STATUS;
}
function guestName(item){
  const name = item.guests?.[0]?.name || '(未填姓名)';
  const count = item.guest_count ?? item.guests?.length ?? 1;
  return count > 1 ? `${name} 等 ${count} 人` : name;
}
function hostName(item){
  const company = item.company_name || '(未指定受訪公司)';
  return item.floor ? `${company} ${item.floor}F` : company;
}
// 連續開關面板時，只採用最後一次查詢的結果。
let loadSeq = 0;
async function load(){
  if(!props.enabled) return;

  const seq = ++loadSeq;
  loading.value = true;
  error.value = '';

  try {
    const [approvalResult, bellResult] = await Promise.all([
      fetchApprovalList({
        status: PENDING_STATUSES,
        page: 1,
        per_page: MAX_ITEMS,
        sort_order: 'desc'
      }),
      fetchGuestBell()
    ]);

    if(seq !== loadSeq) return;

    if(!approvalResult.ok){ error.value = `待審核預約載入失敗：${approvalResult.message}`; return; }

    // 待審核通知
    items.value = approvalResult.data.items || [];
    total.value = approvalResult.data.total ?? items.value.length;
    // 訪客到期通知：查不到(例如角色沒有 api.guest.bell 權限)時不擋待審核，沿用上一次的清單。
    if(bellResult.ok) expiringItems.value = bellResult.data;
    else console.warn('訪客到期通知載入失敗：', bellResult.message);
    // 更新原本待審核數量
    setPendingApprovals(total.value);
    loaded.value = true;

  } catch(err) {
    // 變數不能叫 error，否則會蓋掉上面的 error ref，錯誤訊息顯示不出來。
    console.error('通知載入失敗：', err);
    error.value = '通知載入失敗，請稍後再試';
  } finally {
    if(seq === loadSeq){
      loading.value = false;
    }
  }
}
function handleOpen(){
  open.value = true;
  now.value = Date.now();
  load();
}
function goApprovals(query){
  popoverRef.value?.hide();
  router.push({ path: props.approvalsPath, query });
}
function openItem(item){
  goApprovals({ tab: 'pending', id: String(item.id) });
}
function openExpiringItem(item) {
  popoverRef.value?.hide();

  router.push({ name: 'guest-records', query: { id: String(item.id) } });
}
</script>
<style>
/* 全域樣式(非 scoped)：面板外框 .el-popover 是 Element Plus 產生、掛在 body 底下的元素，scoped 管不到，
   所以一律用 .bell-pop／.bell 前綴限縮範圍。嚴格 CSP 不允許 inline style，這裡不用 :style；
   過渡一律用 var(--app-transition-duration)／var(--app-transition-timing)。 */
.bell-pop.el-popover.el-popper{
  padding: 0;
  overflow: hidden;
  border-radius: 10px;
}
/* 開合動畫：由上往下展開、往上收回(Element Plus 預設只是淡入淡出)。用 clip-path 慢慢露出面板，內容不會被壓扁；
   左右與下方留 -24px，陰影才不會被裁掉。 */
.bell-pop.bell-unfold-enter-active,
.bell-pop.bell-unfold-leave-active{
  transition: clip-path var(--app-transition-duration) var(--app-transition-timing);
}
.bell-pop.bell-unfold-enter-from,
.bell-pop.bell-unfold-leave-to{
  clip-path: inset(0 -24px 100% -24px);
}
.bell-pop.bell-unfold-enter-to,
.bell-pop.bell-unfold-leave-from{
  clip-path: inset(0 -24px -24px -24px);
}
.bell{
  display: flex;
  flex-direction: column;
  width: 360px;
  max-width: calc(100vw - 32px);
  color: #1f2937;
}
.bell__head{
  display: flex;
  gap: 8px;
  align-items: baseline;
  justify-content: space-between;
  padding: 14px 16px 10px;
  border-bottom: 1px solid #eef0f4;
}
.bell__title{
  font-size: 15px;
  font-weight: 700;
  color: #111827;
}
.bell__count{
  font-size: 13px;
  color: #6b7280;
}
.bell__body{
  min-height: 88px;
}
.bell__empty,
.bell__error{
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  align-items: center;
  justify-content: center;
  margin: 0;
  padding: 32px 16px;
  font-size: 14px;
  color: #6b7280;
  text-align: center;
}
.bell__error{
  color: #b42318;
}
.bell__empty-icon{
  font-size: 16px;
  color: #16a34a;
}
.bell__list{
  padding: 0;
  margin: 0;
  list-style: none;
}
.bell__list li + li{
  border-top: 1px solid #f1f3f6;
}
.bell__item{
  display: flex;
  gap: 12px;
  align-items: flex-start;
  width: 100%;
  padding: 12px 16px;
  font: inherit;
  color: inherit;
  text-align: left;
  cursor: pointer;
  background: transparent;
  border: 0;
  transition: background-color var(--app-transition-duration) var(--app-transition-timing);
}
.bell__item:hover,
.bell__item:focus-visible{
  background: #f5f7fb;
  outline: none;
}
/* 左邊的狀態圖示：待審核用沙漏、修改待審核用編輯圖示，顏色都取警示色(跟列表的狀態標籤同一色系)；即將結束、已超時見下方 --expiring／--overdue。 */
.bell__mark{
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  font-size: 14px;
  color: #b45309;
  background: #fef3e2;
  border-radius: 50%;
}
.bell__mark--edit{
  color: #9a3412;
  background: #ffedd5;
}
.bell__text{
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}
.bell__line{
  display: flex;
  gap: 6px;
  align-items: center;
  min-width: 0;
}
.bell__name{
  flex: none;
  font-size: 14px;
  font-weight: 600;
  color: #111827;
}
.bell__host{
  overflow: hidden;
  font-size: 13px;
  color: #4b5563;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.bell__tag{
  flex: none;
  margin-left: auto;
}
.bell__meta{
  justify-content: space-between;
  font-size: 12px;
  color: #6b7280;
}
.bell__ago{
  flex: none;
}
.bell__ago--overdue{
  font-weight: 600;
  color: #b42318;
}
.bell__section{
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 16px;
  font-size: 12px;
  font-weight: 600;
  color: #6b7280;
  background: #f9fafb;
  border-bottom: 1px solid #eef0f4;
}

.bell__mark--expiring{
  color: #b45309;
  background: #fef3c7;
}
/* 已超時：驚嘆號圖示＋錯誤色(和面板的錯誤訊息同一色)，跟「即將結束」的時鐘、警示色分得開。 */
.bell__mark--overdue{
  color: #b42318;
  background: #fee4e2;
}
</style>
