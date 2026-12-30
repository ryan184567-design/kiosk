<template>
  <div class="ivl">
    <!-- 篩選 -->
    <section class="ivl__card ivl__filters">
      <p class="ivl__note">
        <i class="fa-solid fa-circle-info ivl__note-icon" aria-hidden="true"></i>記錄誰在什麼時間看過哪位訪客的證件資料：檢視完整號碼、檢視證件影像，以及在訪客記錄的清單、詳細資料看到隱碼後的證件資訊；紀錄只增不改，無法刪除。
      </p>
      <div class="ivl__filter-row">
        <label class="ivl__field">
          <span class="ivl__label">檢視日期</span>
          <el-date-picker v-model="filters.range" type="daterange" single-panel value-format="YYYY-MM-DD" format="YYYY/MM/DD" range-separator="–" start-placeholder="開始日期" end-placeholder="結束日期" :prefix-icon="GRID_DATE_ICON" class="ivl__range" />
        </label>
        <!-- 查「某位訪客的資料被誰看過」：比對查看當下記下的被查看者姓名(模糊比對)。 -->
        <label class="ivl__field">
          <span class="ivl__label">被檢視者姓名</span>
          <el-input v-model="filters.guest_name" placeholder="請輸入姓名" clearable class="ivl__name" @keyup.enter="handleSearch" />
        </label>
        <label class="ivl__field">
          <span class="ivl__label">預約單號</span>
          <el-input v-model="filters.reservation_id" placeholder="請輸入完整預約單號" clearable class="ivl__input" @keyup.enter="handleSearch" />
        </label>
        <!-- 讀不到使用者清單(沒有權限或載入失敗)時不顯示，其他條件照常可用。 -->
        <label v-if="operators.length" class="ivl__field">
          <span class="ivl__label">操作者</span>
          <el-select v-model="filters.user_id" placeholder="全部" clearable filterable class="ivl__operator">
            <el-option v-for="u in operators" :key="u.value" :label="u.label" :value="u.value" />
          </el-select>
        </label>
        <label class="ivl__field">
          <span class="ivl__label">檢視動作</span>
          <el-select v-model="filters.action" placeholder="全部" clearable class="ivl__select">
            <el-option v-for="(a, value) in VIEW_ACTIONS" :key="value" :label="a.label" :value="value" />
          </el-select>
        </label>
        <div class="ivl__buttons">
          <el-button type="primary" @click="handleSearch">
            <LineIcon name="search" class="ivl__icon" />查詢
          </el-button>
          <el-button @click="handleClear">
            <LineIcon name="refresh" class="ivl__icon" />清除
          </el-button>
        </div>
      </div>
    </section>
    <!-- 列表 -->
    <section class="ivl__card">
      <div class="ivl__head">
        <h3 class="ivl__title">查閱紀錄清單 <span class="ivl__count">(共 {{ total }} 筆)</span></h3>
        <el-button :loading="loading" @click="loadList">
          <LineIcon name="refresh" class="ivl__icon" />重新整理
        </el-button>
      </div>
      <LoadErrorAlert v-if="loadError" class="ivl__notice" :message="loadError" @retry="loadList" />
      <el-table v-loading="loading" :data="rows" row-key="id" empty-text="沒有符合條件的查閱紀錄">
        <el-table-column type="index" label="序號" width="64" :index="indexMethod" />
        <el-table-column label="檢視時間" width="170">
          <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
        </el-table-column>
        <el-table-column label="操作者" min-width="120">
          <template #default="{ row }">{{ row.user_name || '—' }}</template>
        </el-table-column>
        <el-table-column label="檢視動作" width="140" align="center">
          <template #default="{ row }">
            <el-tag :type="actionOf(row).type" effect="plain">{{ actionOf(row).label }}</el-tag>
          </template>
        </el-table-column>
        <!-- 被查看者是查看當下的快照(之後證件資料被清除也還在)；查無資料時後端沒有快照，顯示 —。 -->
        <el-table-column label="被檢視者" min-width="180">
          <template #default="{ row }">
            <div>{{ row.guest_name || '—' }}</div>
            <div v-if="row.guest_id_number_masked" class="ivl__sub">{{ idTypeLabel(row.guest_id_type) }} {{ row.guest_id_number_masked }}</div>
          </template>
        </el-table-column>
        <!-- 預約單已不存在時(查無資料)後端只記得當時查的預約單 ID。 -->
        <el-table-column label="預約單號" width="170">
          <template #default="{ row }">
            <CopyableNo v-if="row.reservation_id" :value="row.reservation_id" />
            <span v-else-if="row.guest_applies_id" class="ivl__muted">ID {{ row.guest_applies_id }}</span>
            <template v-else>—</template>
          </template>
        </el-table-column>
        <el-table-column label="結果" width="100" align="center">
          <template #default="{ row }">
            <el-tag :type="resultOf(row).type">{{ resultOf(row).label }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="來源 IP" width="140">
          <template #default="{ row }">{{ row.ip || '—' }}</template>
        </el-table-column>
      </el-table>
      <div class="ivl__pager">
        <div class="ivl__pager-size">
          <span>每頁顯示</span>
          <el-select v-model="perPage" class="ivl__size" @change="handlePerPageChange">
            <el-option v-for="n in [10, 20, 50]" :key="n" :label="`${n} 筆`" :value="n" />
          </el-select>
        </div>
        <span class="ivl__pager-info">第 {{ page }} / {{ pageCount }} 頁，共 {{ total }} 筆</span>
        <el-pagination v-model:current-page="page" :page-size="perPage" :total="total" layout="prev, pager, next" background @current-change="loadList" />
      </div>
    </section>
  </div>
</template>
<script setup>
/* *****************************************
File: IdViewLogs.vue
Author: Callum
Date: 2026-12-23
Description: 訪客管理「資料查閱紀錄」：查詢誰在什麼時間看過哪位訪客的證件資料(篩選、列表、分頁)。
***************************************** */
// 後端 GuestIdController@idViewLogs：GET /api/guest/id-view-logs(只有 admin 端口，權限 api.guest.idViewLogs)，由新到舊排序。
// 2026-12-24 後端改版(cliffdean 0d5c9dc)：拿掉 fields，改記被查看者快照(guest_name、guest_id_type、guest_id_number_masked)；
// 動作多了 view_list／view_detail(訪客記錄列表、詳細資料顯示脫敏證件資訊，每次顯示都記)。
import { computed, onMounted, reactive, ref } from 'vue';
import CopyableNo from '../../components/CopyableNo.vue';
import { fetchIdViewLogs, fetchIdViewOperators } from '../../api/guest';
import LoadErrorAlert from './components/LoadErrorAlert.vue';
import LineIcon from './components/LineIcon.vue';
import { GRID_DATE_ICON } from './components/dateIcon';
// 查看動作、結果：對應 API 文件的字典 guest_id_view_action、guest_id_view_result。
// 前兩種是解密查看(看到完整號碼或影像，較敏感，顏色較顯眼)，後兩種畫面上只有脫敏資訊。下拉選單照這個順序。
const VIEW_ACTIONS = {
  view_info: { label: '檢視完整號碼', type: 'warning' },
  view_image: { label: '檢視證件影像', type: 'danger' },
  view_detail: { label: '詳細資料瀏覽', type: 'primary' },
  view_list: { label: '清單瀏覽', type: 'info' },
};
const VIEW_RESULTS = {
  success: { label: '成功', type: 'success' },
  not_found: { label: '查無資料', type: 'info' },
  error: { label: '解密失敗', type: 'danger' },
};
const ID_TYPE_LABELS = { twid: '身分證', insurance: '健保卡', passport: '護照' };
function emptyFilters(){
  return { range: null, guest_name: '', reservation_id: '', user_id: '', action: '' };
}
// 篩選分成兩份(做法同訪客記錄頁)：filters 是畫面上的草稿，按「查詢」「清除」才套用到 applied；
// 換頁、改每頁筆數、重新整理都用 applied，才不會改了條件沒按查詢，換頁卻用了新條件。
const filters = reactive(emptyFilters());
const applied = reactive(emptyFilters());
const operators = ref([]);
const page = ref(1);
const perPage = ref(10);
const total = ref(0);
const rows = ref([]);
const loading = ref(false);
const loadError = ref('');
const pageCount = computed(() => Math.max(Math.ceil(total.value / perPage.value), 1));
// 後端若新增了字典沒有的值，照原值顯示，不讓表格壞掉。
function actionOf(row){
  return VIEW_ACTIONS[row.action] || { label: row.action || '—', type: 'info' };
}
function resultOf(row){
  return VIEW_RESULTS[row.result] || { label: row.result || '—', type: 'info' };
}
function idTypeLabel(type){
  return ID_TYPE_LABELS[type] || '';
}
// '2026-12-23 14:05:09' → '2026/12/23 14:05:09'
function formatDateTime(value){
  return value ? String(value).replace(/^(\d{4})-(\d{2})-(\d{2})/, '$1/$2/$3') : '—';
}
// 序號跨頁連續：第 2 頁(每頁 10 筆)從 11 開始。
function indexMethod(index){
  return (page.value - 1) * perPage.value + index + 1;
}
// 連續換頁時，比較慢的舊回應不能蓋掉新的：只採用最後一次請求的結果。
let listSeq = 0;
async function loadList(){
  const seq = ++listSeq;
  loading.value = true;
  loadError.value = '';
  const result = await fetchIdViewLogs({
    date_from: applied.range?.[0],
    date_to: applied.range?.[1],
    guest_name: applied.guest_name.trim(),
    reservation_id: applied.reservation_id.trim(),
    user_id: applied.user_id,
    action: applied.action,
    page: page.value,
    per_page: perPage.value,
  });
  if(seq !== listSeq) return;
  loading.value = false;
  if(!result.ok){
    loadError.value = `查閱紀錄載入失敗：${result.message}`;
    return;
  }
  rows.value = result.data.items || [];
  total.value = result.data.total ?? rows.value.length;
}
async function loadOperators(){
  const result = await fetchIdViewOperators();
  if(result.ok) operators.value = result.data;
}
function handleSearch(){
  Object.assign(applied, { ...filters, range: filters.range ? [...filters.range] : null });
  page.value = 1;
  loadList();
}
function handleClear(){
  Object.assign(filters, emptyFilters());
  handleSearch();
}
function handlePerPageChange(){
  page.value = 1;
  loadList();
}
onMounted(() => {
  loadList();
  loadOperators();
});
</script>
<style scoped>
.ivl__card{
  padding: 16px;
  background: #ffffff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
}
.ivl__filters{
  margin-bottom: 16px;
}
.ivl__note{
  display: flex;
  gap: 8px;
  align-items: center;
  margin: 0 0 14px;
  font-size: 13px;
  color: #6b7280;
}
.ivl__note-icon{
  color: #9ca3af;
}
.ivl__filter-row{
  display: flex;
  flex-wrap: wrap;
  gap: 12px 18px;
  align-items: flex-end;
}
.ivl__field{
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.ivl__label{
  font-size: 14px;
  font-weight: 600;
  color: #374151;
}
.ivl__range{
  width: 270px;
}
.ivl__input{
  width: 200px;
}
.ivl__name{
  width: 160px;
}
/* 被查看者欄的第二行(證件類型＋脫敏號碼) */
.ivl__sub{
  margin-top: 2px;
  font-size: 12px;
  color: #6b7280;
}
.ivl__operator{
  width: 180px;
}
.ivl__select{
  width: 160px;
}
.ivl__buttons{
  display: flex;
  gap: 8px;
}
.ivl__icon{
  margin-right: 6px;
}
.ivl__head{
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}
.ivl__title{
  display: flex;
  gap: 10px;
  align-items: center;
  margin: 0;
  font-size: 17px;
  font-weight: 600;
  color: #1f2937;
}
/* 標題左側的藍色直條，與訪客記錄頁一致。 */
.ivl__title::before{
  width: 4px;
  height: 18px;
  content: '';
  background: var(--el-color-primary);
  border-radius: 2px;
}
.ivl__count{
  font-size: 14px;
  font-weight: 400;
  color: #6b7280;
}
.ivl__notice{
  margin-bottom: 14px;
}
.ivl__muted{
  color: #9ca3af;
}
.ivl__pager{
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  margin-top: 14px;
  font-size: 14px;
  color: #374151;
}
.ivl__pager-size{
  display: inline-flex;
  gap: 8px;
  align-items: center;
}
.ivl__size{
  width: 100px;
}
</style>
