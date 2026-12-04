<template>
  <div class="adv">
    <section class="adv__main">
      <div class="adv__toolbar">
        <el-input v-model="keyword" class="adv__keyword" placeholder="關鍵字：廣告名稱" clearable>
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <div class="adv__actions">
          <el-button :loading="loading" @click="load">
            <i v-if="!loading" class="fa-solid fa-rotate adv__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <!-- TODO：新增廣告（上傳素材＋播放設定的對話框），呼叫 createAdvertisement -->
          <el-button type="primary" @click="handleCreate">
            <i class="fa-solid fa-plus adv__icon" aria-hidden="true"></i>新增廣告
          </el-button>
        </div>
      </div>
      <LoadErrorAlert v-if="loadError" class="adv__notice" :message="loadError" @retry="load" />
      <!-- 列表依播放順序排列（sort 小的先播）。TODO：拖曳調整順序，放開後呼叫 saveOrder -->
      <el-table v-loading="loading" :data="visibleItems" row-key="id" empty-text="還沒有廣告，請按「新增廣告」上傳素材">
        <el-table-column type="index" label="順序" width="70" />
        <!-- TODO：素材預覽縮圖／影片圖示，用 fetchAdvertisementBlobUrl 取得預覽網址 -->
        <el-table-column prop="title" label="廣告名稱" min-width="180" show-overflow-tooltip />
        <el-table-column label="類型" width="90">
          <template #default="{ row }">{{ row.media_type === 'video' ? '影片' : '圖片' }}</template>
        </el-table-column>
        <el-table-column label="播放秒數" width="100">
          <template #default="{ row }">{{ row.duration ? `${row.duration} 秒` : (row.media_type === 'video' ? '完整長度' : '預設 10 秒') }}</template>
        </el-table-column>
        <el-table-column label="播放時間" min-width="240">
          <template #default="{ row }">{{ scheduleText(row) }}</template>
        </el-table-column>
        <el-table-column label="訪客機" min-width="120">
          <template #default="{ row }">{{ row.kiosk_ids.length ? row.kiosk_ids.join('、') : '全部' }}</template>
        </el-table-column>
        <el-table-column label="啟用" width="80">
          <template #default="{ row }">
            <el-switch :model-value="row.is_enabled" :loading="busyId === row.id" @change="(value) => toggleEnabled(row, value)" />
          </template>
        </el-table-column>
        <el-table-column label="操作" width="140" fixed="right">
          <template #default="{ row }">
            <!-- TODO：編輯對話框（修改播放設定、替換素材），呼叫 updateAdvertisement、replaceAdvertisementFile -->
            <el-button link type="primary" @click="handleEdit(row)">編輯</el-button>
            <el-button link type="danger" :loading="busyId === row.id" @click="handleDelete(row)">刪除</el-button>
          </template>
        </el-table-column>
      </el-table>
    </section>
  </div>
</template>
<script setup>
/* *****************************************
File: AdvertisementList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-04
Description: 廣告管理頁（骨架）：已完成列表載入、關鍵字篩選、啟用開關、刪除；新增／編輯對話框、素材預覽、拖曳排序留給前端完成（見 TODO）。
***************************************** */
// 後端行為提醒：
// - 素材：圖片 jpg／png／gif／webp（10 MB 內）、影片 mp4／webm（300 MB 內）；類型由後端依檔案內容判斷。
// - 播放設定都是選填，不填代表不限制，各條件同時成立才會播：有效期間、每日時段（起訖要成對、可跨午夜）、星期（1=週一…7=週日）。
// - kiosk_ids 空陣列＝全部訪客機都播。
// - 新增的廣告自動排在最後；順序用 reorderAdvertisements 一次送出完整 id 清單。
// - 修改設定用 PUT（欄位傳 null＝清除）；換素材是另一支 API（replaceAdvertisementFile）。
import { computed, onMounted, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { deleteAdvertisement, fetchAdvertisements, reorderAdvertisements, updateAdvertisement } from '../../api/advertisement';
import LoadErrorAlert from './components/LoadErrorAlert.vue';

const items = ref([]);
const loading = ref(false);
const loadError = ref('');
const keyword = ref('');
const busyId = ref(null);

const visibleItems = computed(() => {
  const text = keyword.value.trim().toLowerCase();
  return text ? items.value.filter((item) => item.title.toLowerCase().includes(text)) : items.value;
});

const WEEKDAY_NAMES = ['', '一', '二', '三', '四', '五', '六', '日'];

// 把播放設定整理成一行文字：有效期間／每日時段／星期，沒設定的就是「不限」。
function scheduleText(item){
  const range = item.start_at || item.end_at ? `${item.start_at || '不限'} ～ ${item.end_at || '不限'}` : '期間不限';
  const daily = item.daily_start && item.daily_end ? `${item.daily_start}～${item.daily_end}` : '全天';
  const days = item.weekdays.length ? `週${item.weekdays.map((d) => WEEKDAY_NAMES[d]).join('、')}` : '每天';
  return `${range}；${daily}；${days}`;
}

let loadSeq = 0;
async function load(){
  const seq = ++loadSeq;
  loading.value = true;
  loadError.value = '';
  const result = await fetchAdvertisements();
  if(seq !== loadSeq) return result;
  loading.value = false;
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

// TODO：新增廣告對話框（參考 SlotList.vue 的 el-dialog 寫法）。欄位見 api/advertisement.js 的 createAdvertisement。
function handleCreate(){
  ElMessage.info('尚未實作：新增廣告對話框');
}

// TODO：編輯對話框。
function handleEdit(){
  ElMessage.info('尚未實作：編輯廣告對話框');
}

// TODO：拖曳排序完成後呼叫，ids 為目前列表由上到下的廣告 id。失敗時要重新 load 還原畫面。
// eslint-disable-next-line no-unused-vars
async function saveOrder(ids){
  const result = await reorderAdvertisements(ids);
  if(!result.ok){
    ElMessage.error(result.message);
    await load();
  }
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
</style>
