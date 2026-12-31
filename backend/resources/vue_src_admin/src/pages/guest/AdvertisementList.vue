<template>
  <div class="adv">
    <section class="adv__main">
      <div class="adv__toolbar">
        <el-input v-model="keyword" class="adv__keyword" placeholder="關鍵字：廣告名稱" clearable>
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <div class="adv__actions">
          <el-button :loading="loading" :disabled="savingOrder" @click="load">
            <i v-if="!loading" class="fa-solid fa-rotate adv__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <el-button type="primary" @click="handleCreate">
            <i class="fa-solid fa-plus adv__icon" aria-hidden="true"></i>新增廣告
          </el-button>
        </div>
      </div>
      <LoadErrorAlert v-if="loadError" class="adv__notice" :message="loadError" @retry="load" />
      <p v-if="items.length > 1" class="adv__tip">{{ keyword.trim() ? '搜尋中無法調整順序，清除關鍵字後即可拖曳。' : '由上到下依序播放；拖曳左側的把手(或選到把手後按鍵盤上下鍵)可以調整順序。' }}</p>
      <!-- 列表依播放順序排列（sort 小的先播）。拖曳事件掛在外層，才抓得到滑過哪一列。 -->
      <div @dragover="handleDragOver" @drop="handleDrop">
        <el-table ref="tableRef" v-loading="loading" :data="visibleItems" row-key="id" :row-class-name="rowClass" empty-text="還沒有廣告，請按「新增廣告」上傳素材" class="adv__table is-row-clickable" @row-click="handleRowClick">
          <el-table-column label="順序" column-key="order" width="78" class-name="adv__control">
            <template #default="{ row }">
              <div class="adv__order">
                <!-- 用 span 而不是 button：Firefox 不能拖曳 button。 -->
                <span class="adv__handle" :class="{ 'adv__handle--off': !canReorder }" role="button" tabindex="0" :draggable="canReorder" :data-ad-id="row.id" :aria-disabled="!canReorder" :aria-label="`調整 ${row.title} 的播放順序(上下鍵)`" @dragstart="handleDragStart($event, row)" @dragend="resetDrag" @keydown.up.prevent="moveByKey(row, -1)" @keydown.down.prevent="moveByKey(row, 1)">
                  <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i>
                </span>
                <span>{{ items.indexOf(row) + 1 }}</span>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="廣告名稱" min-width="220">
            <template #default="{ row }">
              <div class="adv__item">
                <div class="adv__thumb">
                  <i v-if="row.media_type === 'video'" class="fa-solid fa-film" aria-hidden="true"></i>
                  <img v-else-if="thumbs[row.id]?.url" :src="thumbs[row.id].url" alt="" draggable="false" @error="thumbs[row.id].failed = true; thumbs[row.id].url = ''" />
                  <i v-else-if="thumbs[row.id]?.failed" class="fa-solid fa-image" title="縮圖載入失敗" aria-hidden="true"></i>
                  <i v-else class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
                </div>
                <!-- 整列都能點開編輯；名稱做成按鈕，只用鍵盤的人也能打開。 -->
                <button type="button" class="adv__name" :title="row.title" :aria-label="`編輯廣告 ${row.title}`" @click.stop="handleEdit(row)">{{ row.title }}</button>
              </div>
            </template>
          </el-table-column>
          <el-table-column label="類型" width="76">
            <template #default="{ row }">{{ row.media_type === 'video' ? '影音' : '影像' }}</template>
          </el-table-column>
          <el-table-column label="播放秒數" width="100">
            <template #default="{ row }">{{ row.duration ? `${row.duration} 秒` : (row.media_type === 'video' ? '完整長度' : '預設 10 秒') }}</template>
          </el-table-column>
          <el-table-column width="108">
            <template #header>
              <span>播放狀態</span>
              <el-tooltip content="依啟用開關與播放時間推算，不是訪客機實際回報的狀態。" placement="top">
                <i class="fa-regular fa-circle-question adv__help" tabindex="0" aria-label="播放狀態說明"></i>
              </el-tooltip>
            </template>
            <template #default="{ row }">
              <el-tag :type="playStatus(row, now).type" disable-transitions>{{ playStatus(row, now).label }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="播放時間" min-width="200">
            <template #default="{ row }">
              <div>{{ periodText(row) }}</div>
              <div class="adv__repeat">{{ repeatText(row) }}</div>
            </template>
          </el-table-column>
          <el-table-column label="訪客機" min-width="100">
            <template #default="{ row }">{{ row.kiosk_ids.length ? row.kiosk_ids.join('、') : '全部' }}</template>
          </el-table-column>
          <el-table-column label="啟用" column-key="enabled" width="76" class-name="adv__control">
            <template #default="{ row }">
              <el-switch :model-value="row.is_enabled" :loading="busyId === row.id" @change="(value) => toggleEnabled(row, value)" />
            </template>
          </el-table-column>
          <el-table-column label="操作" column-key="actions" width="76" fixed="right" class-name="adv__control">
            <template #default="{ row }">
              <el-button link type="danger" :loading="busyId === row.id" @click="handleDelete(row)">刪除</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>
    </section>
    <AdvertisementDialog v-model="dialogVisible" :ad="editing" :known-kiosks="knownKiosks" @saved="load" @replaced="dropThumb" />
  </div>
</template>
<script setup>
/* *****************************************
File: AdvertisementList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 廣告管理頁：列表、關鍵字篩選、啟用開關、刪除、新增／編輯（點列表任一列開啟，AdvertisementDialog.vue，Callum 2026-12-04）；
素材縮圖(useAdThumbs.js)、播放狀態與時間顯示(adSchedule.js)、拖曳排序（Callum 2026-12-04）。
***************************************** */
// 後端行為提醒：
// - 素材：圖片 jpg／png／gif／webp（10 MB 內）、影片 mp4／webm（300 MB 內）；類型由後端依檔案內容判斷。
// - 播放設定都是選填，不填代表不限制，各條件同時成立才會播：有效期間、每日時段（起訖要成對、可跨午夜）、星期（1=週一…7=週日）。
// - kiosk_ids 空陣列＝全部訪客機都播。
// - 新增的廣告自動排在最後；順序用 reorderAdvertisements 一次送出完整 id 清單。
// - 修改設定用 PUT（欄位傳 null＝清除）；換素材是另一支 API（replaceAdvertisementFile）。
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { deleteAdvertisement, fetchAdvertisements, reorderAdvertisements, updateAdvertisement } from '../../api/advertisement';
import { periodText, playStatus, repeatText } from './adSchedule';
import AdvertisementDialog from './components/AdvertisementDialog.vue';
import LoadErrorAlert from './components/LoadErrorAlert.vue';
import { useAdThumbs } from './useAdThumbs';

const items = ref([]);
const loading = ref(false);
const loadError = ref('');
const keyword = ref('');
const busyId = ref(null);

const visibleItems = computed(() => {
  const text = keyword.value.trim().toLowerCase();
  return text ? items.value.filter((item) => item.title.toLowerCase().includes(text)) : items.value;
});

const { thumbs, dropThumb } = useAdThumbs(items);

// 播放狀態跟著時間走：頁面開著不動，到了時段也要跟著變。
const now = ref(new Date());
const clock = setInterval(() => { now.value = new Date(); }, 15000);
onBeforeUnmount(() => clearInterval(clock));

let loadSeq = 0;
async function load(){
  const seq = ++loadSeq;
  loading.value = true;
  loadError.value = '';
  const result = await fetchAdvertisements();
  if(seq !== loadSeq) return result;
  loading.value = false;
  now.value = new Date();
  if(result.ok){
    items.value = result.data.items || [];
  }else{
    loadError.value = `廣告載入失敗：${result.message}`;
  }
  return result;
}

async function toggleEnabled(row, value){
  busyId.value = row.id;
  const result = await updateAdvertisement(row.id, { is_enabled: value });
  busyId.value = null;
  if(!result.ok){
    ElMessage.error(result.message);
    return;
  }
  row.is_enabled = value;
}

async function handleDelete(row){
  try{
    await ElMessageBox.confirm(`確定要刪除廣告「${row.title}」嗎？素材檔案會一併刪除，訪客機下次同步後不再播放。`, '刪除廣告', {
      confirmButtonText: '刪除', cancelButtonText: '取消', type: 'warning',
    });
  }catch{
    return;
  }
  busyId.value = row.id;
  const result = await deleteAdvertisement(row.id);
  busyId.value = null;
  if(!result.ok){
    ElMessage.error(result.message);
    return;
  }
  ElMessage.success(`已刪除廣告 ${row.title}`);
  await load();
}

// ── 新增、編輯（視窗在 components/AdvertisementDialog.vue）──
const dialogVisible = ref(false);
const editing = ref(null); // 正在編輯的廣告；null＝新增
const knownKiosks = computed(() => [...new Set(items.value.flatMap((item) => item.kiosk_ids || []))].sort());

function handleCreate(){
  editing.value = null;
  dialogVisible.value = true;
}

function handleEdit(row){
  editing.value = row;
  dialogVisible.value = true;
}

// 點列表任一列開啟編輯；「順序」「啟用」「操作」欄是把手、開關和刪除，點到旁邊的空白也不開，免得按偏了跳出視窗。
// 在表格上拖曳選取文字(例如要複製名稱)時也不開。
function handleRowClick(row, column){
  if(['order', 'enabled', 'actions'].includes(column?.columnKey)) return;
  if(window.getSelection()?.toString()) return;
  handleEdit(row);
}

// ── 調整播放順序 ──
const tableRef = ref(null);
const savingOrder = ref(false);
const dragId = ref(null);
const dropAt = ref(null); // { id: 滑到哪一列, after: 插在它下面嗎 }
// 搜尋中看到的只是一部分，排了也不知道跟沒顯示的誰先誰後，所以不給排。
const canReorder = computed(() => !keyword.value.trim() && !loading.value && !savingOrder.value && items.value.length > 1);

function rowClass({ row }){
  if(dragId.value === null) return '';
  if(row.id === dragId.value) return 'adv__row--dragging';
  if(row.id !== dropAt.value?.id) return '';
  return dropAt.value.after ? 'adv__row--after' : 'adv__row--before';
}

function handleDragStart(event, row){
  if(!canReorder.value) return;
  dragId.value = row.id;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', String(row.id));
  // 拖著走的影像用整列，不只是把手那個小圖示。
  const line = event.target.closest('tr');
  if(line) event.dataTransfer.setDragImage(line, 24, line.offsetHeight / 2);
}

function handleDragOver(event){
  if(dragId.value === null) return;
  const line = event.target.closest?.('tr.el-table__row');
  if(!line) return;
  event.preventDefault();
  const row = visibleItems.value[[...line.parentNode.children].indexOf(line)];
  if(!row) return;
  const box = line.getBoundingClientRect();
  const after = event.clientY > box.top + box.height / 2;
  if(dropAt.value?.id !== row.id || dropAt.value.after !== after) dropAt.value = { id: row.id, after };
}

function resetDrag(){
  dragId.value = null;
  dropAt.value = null;
}

function handleDrop(event){
  if(dragId.value === null) return;
  event.preventDefault();
  const from = items.value.findIndex((item) => item.id === dragId.value);
  const over = items.value.findIndex((item) => item.id === dropAt.value?.id);
  const after = dropAt.value?.after;
  resetDrag();
  if(from < 0 || over < 0) return;
  let to = over + (after ? 1 : 0);
  if(from < to) to -= 1; // 先抽掉原本那一個，後面的位置會往前一格
  move(from, to);
}

async function moveByKey(row, step){
  if(!canReorder.value) return;
  const from = items.value.indexOf(row);
  const to = from + step;
  if(to < 0 || to >= items.value.length) return;
  await move(from, to);
  // 列的位置換了之後焦點會跑掉，放回同一則廣告的把手，才能連續按。
  await nextTick();
  tableRef.value?.$el.querySelector(`[data-ad-id="${row.id}"]`)?.focus();
}

// 先把畫面排好再存；存失敗就重新載入，回到後端實際的順序。
async function move(from, to){
  if(from === to || !canReorder.value) return;
  const next = [...items.value];
  next.splice(to, 0, ...next.splice(from, 1));
  items.value = next;
  savingOrder.value = true;
  const result = await reorderAdvertisements(next.map((item) => item.id));
  savingOrder.value = false;
  if(!result.ok){
    ElMessage.error(`播放順序沒有儲存：${result.message}`);
    await load();
    return;
  }
  ElMessage.success('播放順序已更新');
}

onMounted(load);
</script>
<style scoped>
.adv__main{
  padding: 16px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
}
.adv__toolbar{
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 14px;
}
.adv__keyword{
  width: 300px;
  max-width: 100%;
}
.adv__actions{
  display: flex;
  gap: 8px;
}
.adv__icon{
  margin-right: 6px;
}
.adv__notice{
  margin-bottom: 14px;
}
.adv__tip{
  margin: 0 0 10px;
  font-size: 13px;
  color: #6b7280;
}
.adv__table :deep(.el-table__row){
  cursor: pointer;
}
.adv__table :deep(.el-table__row .adv__control){
  cursor: default;
}
.adv__table :deep(.adv__row--dragging){
  opacity: .45;
}
/* 放下去會插在哪裡：在目標列的上緣或下緣畫一條線。 */
.adv__table :deep(.adv__row--before > td){
  box-shadow: inset 0 2px 0 var(--el-color-primary);
}
.adv__table :deep(.adv__row--after > td){
  box-shadow: inset 0 -2px 0 var(--el-color-primary);
}
.adv__order{
  display: flex;
  gap: 8px;
  align-items: center;
}
.adv__handle{
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 28px;
  color: #9ca3af;
  cursor: grab;
  border-radius: 4px;
  transition: color var(--app-transition-duration) var(--app-transition-timing), background-color var(--app-transition-duration) var(--app-transition-timing);
}
.adv__handle:hover,.adv__handle:focus-visible{
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}
.adv__handle--off,.adv__handle--off:hover{
  color: #d1d5db;
  cursor: default;
  background: transparent;
}
.adv__item{
  display: flex;
  gap: 12px;
  align-items: center;
  min-width: 0;
}
.adv__thumb{
  display: flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 80px;
  height: 48px;
  overflow: hidden;
  font-size: 18px;
  color: #9ca3af;
  background: #111827;
  border-radius: 6px;
}
.adv__thumb img{
  width: 100%;
  height: 100%;
  object-fit: contain;
}
.adv__help{
  margin-left: 4px;
  color: #9ca3af;
}
.adv__repeat{
  font-size: 13px;
  color: #6b7280;
}
.adv__name{
  min-width: 0;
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
.adv__table :deep(.el-table__row:hover) .adv__name,.adv__name:focus-visible{
  color: var(--el-color-primary);
}
</style>
