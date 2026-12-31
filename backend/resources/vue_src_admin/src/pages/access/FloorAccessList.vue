<template>
  <section class="ds__card">
    <div class="ds__toolbar">
      <div class="ds__actions">
        <el-button :loading="loading" @click="load">
          <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
        </el-button>
        <el-button type="primary" :disabled="!ready" @click="openDialog(null)">
          <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增樓層設定
        </el-button>
      </div>
    </div>
    <p class="ds__note"><i class="fa-solid fa-circle-info ds__icon" aria-hidden="true"></i>設定訪客到某一樓層時，訪客卡可以搭到哪些樓層、可以刷哪些卡機。每個樓層只能有一筆。</p>
    <el-alert v-if="needApi" class="ds__notice" type="warning" :closable="false" show-icon title="還沒有設定門禁主機網址，無法讀取樓層設定">
      <router-link :to="{ name: 'access-api' }">前往「門禁API設定」新增名稱為 BuildingPlus 的網址</router-link>
    </el-alert>
    <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="load" />
    <el-table v-loading="loading" :data="items" class="ds__table--clickable is-row-clickable" :row-class-name="rowClass" :empty-text="ready ? '還沒有樓層設定' : '無法顯示資料'" @row-click="handleRowClick">
      <el-table-column label="樓層" width="90" align="center">
        <!-- 整列都能點開編輯；樓層做成按鈕，只用鍵盤的人也能打開。 -->
        <template #default="{ row }"><button type="button" class="ds__rowname" :aria-label="`編輯 ${floorName(row.floor)} 的樓層設定`" @click.stop="openDialog(row)">{{ floorName(row.floor) }}</button></template>
      </el-table-column>
      <el-table-column label="說明" prop="remark" min-width="160" />
      <el-table-column label="電梯可到樓層" min-width="260">
        <template #default="{ row }">
          <p v-for="(d, i) in row.floors_by_device || []" :key="i" class="flr__device"><b :title="d.device_name">{{ shortId(d.device_name) }}</b>：{{ d.floors }}</p>
          <span v-if="!row.floors_by_device?.length">—</span>
        </template>
      </el-table-column>
      <el-table-column label="可通行卡機數" prop="access_control_count" width="120" align="center" />
      <el-table-column label="操作" column-key="actions" width="100" align="center" class-name="ds__control">
        <template #default="{ row }">
          <el-button link type="danger" :loading="busyId === row.id" @click="handleDelete(row)">
            <i class="fa-regular fa-trash-can ds__icon" aria-hidden="true"></i>刪除
          </el-button>
        </template>
      </el-table-column>
    </el-table>
    <el-dialog v-model="dialogVisible" :before-close="confirmClose" :title="editingId ? '編輯樓層設定' : '新增樓層設定'" width="760px">
      <el-form ref="formRef" scroll-to-error :model="form" :rules="rules" label-position="top" @submit.prevent="handleSave">
        <el-form-item label="樓層" prop="floor">
          <el-input-number v-model="form.floor" :min="-10" :max="100" :precision="0" />
          <p class="ds__hint">要和門牌設定的樓層一致，地下樓層填負數。</p>
        </el-form-item>
        <el-form-item label="說明" prop="remark">
          <el-input v-model="form.remark" maxlength="200" show-word-limit placeholder="例如 5 樓訪客卡" />
        </el-form-item>
        <el-form-item label="電梯可到樓層">
          <p v-if="!elevators.length" class="ds__hint">目前沒有電梯資料。</p>
          <fieldset v-for="lift in elevators" :key="lift.deviceId" class="flr__lift">
            <legend :title="lift.deviceId">{{ lift.name }}</legend>
            <el-checkbox-group v-model="form.lifts[lift.deviceId]" @change="syncLiftControl(lift.deviceId)">
              <el-checkbox v-for="f in lift.floors" :key="f.Floor" :value="f.Floor">{{ f.Label }}</el-checkbox>
            </el-checkbox-group>
          </fieldset>
        </el-form-item>
        <el-form-item label="可通行的梯控卡機">
          <div v-for="(row, i) in form.controls" :key="i" class="flr__control">
            <el-select v-model="row.DeviceId" class="flr__device-id" filterable allow-create default-first-option placeholder="選擇卡機" aria-label="卡機" @change="onDeviceChange(row)">
              <el-option v-for="d in devices" :key="d.DeviceId" :label="deviceLabel(d)" :value="d.DeviceId" />
            </el-select>
            <el-select v-if="modesOf(row.DeviceId, row.AccessMode).length" v-model="row.AccessMode" class="flr__mode" placeholder="通行模式" aria-label="通行模式" @change="keepRow(row)">
              <el-option v-for="m in modesOf(row.DeviceId, row.AccessMode)" :key="m.value" :label="m.label" :value="m.value" />
            </el-select>
            <el-input-number v-else v-model="row.AccessMode" class="flr__mode" :min="0" :precision="0" controls-position="right" placeholder="模式" aria-label="通行模式" />
            <el-select v-model="row.AccessScheduleId" class="flr__schedule" filterable allow-create default-first-option placeholder="選擇通行時間" aria-label="通行時間" @change="keepRow(row)">
              <el-option v-for="s in schedules" :key="s.ScheduleId" :label="scheduleLabel(s)" :value="s.ScheduleId" :title="s.WeekSummary" />
            </el-select>
            <el-button link type="danger" title="移除這臺卡機" aria-label="移除這臺卡機" @click="form.controls.splice(i, 1)">
              <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </el-button>
          </div>
          <div class="flr__add">
            <el-button @click="addControl">
              <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增卡機
            </el-button>
          </div>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleSave">{{ editingId ? '儲存' : '新增' }}</el-button>
      </template>
    </el-dialog>
  </section>
</template>
<script setup>
/* *****************************************
File: FloorAccessList.vue
Author: Callum
Date: 2026-11-27
Description: 門禁設定「訪客樓層權限設定」：各樓層訪客卡可到樓層與可通行卡機的列表、新增、編輯(點列表任一列)、刪除。沒有設計稿，依現有 API 規劃。
***************************************** */
// 後端限制：
// - 沒有門禁主機網址就不能報到(正式版門禁服務的列表 API 也會 500)，所以先查 API 設定。
// - 卡機、通行時間清單跟列表一起回傳；正式版門禁服務連不上主機時會是空的，所以下拉選單保留手動輸入。
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { createFloorAccess, deleteFloorAccess, fetchAccessApis, fetchFloorAccess, fetchFloorAccesses, updateFloorAccess } from '../../api/access';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { useDiscardGuard } from '../../components/useDiscardGuard';
const items = ref([]);
const elevatorList = ref([]); // [{ deviceId, floors: [{ Floor, Label }] }]
const devices = ref([]);
const schedules = ref([]);
const loading = ref(false);
const loadError = ref('');
const needApi = ref(false);
const ready = ref(false); // 列表讀取成功才能新增(要用它擋重複樓層、帶出電梯選項)
const busyId = ref(null);
const openingId = ref(null);
const floorName = (n) => (Number(n) < 0 ? `B${-Number(n)}` : `${n}F`);
// 裝置 ID 很長，只顯示前 8 碼，完整內容放在 title。
const shortId = (text) => (/^[0-9a-f]{8}-[0-9a-f-]{27}$/i.test(text) ? text.slice(0, 8) : text);
const deviceById = computed(() => new Map(devices.value.map((d) => [d.DeviceId, d])));
const elevators = computed(() => elevatorList.value.map((e) => ({ ...e, name: deviceById.value.get(e.deviceId)?.DeviceName || shortId(e.deviceId) })));
const deviceLabel = (d) => (d.OrganizeName ? `${d.DeviceName}(${d.OrganizeName})` : d.DeviceName);
const scheduleLabel = (s) => `${s.Name}(${s.OrganizeName || '共用'})`;
const MODE_LABELS = { Card: '刷卡', 'Card / PIN': '刷卡或密碼', PIN: '密碼', 'Card + PIN': '刷卡加密碼', 'Not Enrolled': '未登錄' };
// 門禁系統的名稱長得像「L2 (Card)」，用括號裡的字判斷。
const modeName = (description) => /\((.+)\)/.exec(description)?.[1] ?? description;
// 訪客只拿卡、沒有密碼，所以只列「刷卡」。
// current：這一列原本的模式。舊資料存了別種模式時也要列出來，才顯示得出名稱、不會被改掉。
const modesOf = (deviceId, current) => (deviceById.value.get(deviceId)?.AccessModeList || [])
  .filter((m) => modeName(m.Description) === 'Card' || m.AccessModeType === current)
  .map((m) => ({ value: m.AccessModeType, label: MODE_LABELS[modeName(m.Description)] || m.Description }));
// 只有一個選項時直接帶入，不用再點；有多個通行時間時仍由使用者選。
function fillDefaults(row){
  const modes = modesOf(row.DeviceId);
  if(isBlank(row.AccessMode) && modes.length === 1) row.AccessMode = modes[0].value;
  if(isBlank(row.AccessScheduleId) && schedules.value.length === 1) row.AccessScheduleId = schedules.value[0].ScheduleId;
  return row;
}
// 使用者自己改過的列，不再當成自動帶出的列(取消樓層時不收掉)。
function keepRow(row){
  delete row.auto;
}
// 換卡機後，原本選的模式新卡機不支援就清掉，再帶入新卡機的預設值。
function onDeviceChange(row){
  keepRow(row);
  const modes = modesOf(row.DeviceId);
  if(modes.length && !modes.some((m) => m.value === row.AccessMode)) row.AccessMode = undefined;
  fillDefaults(row);
}
async function load(){
  loading.value = true;
  loadError.value = '';
  needApi.value = false;
  ready.value = false;
  const apis = await fetchAccessApis();
  if(!apis.ok){
    loading.value = false;
    loadError.value = `門禁 API 設定載入失敗：${apis.message}`;
    return apis;
  }
  if(!(apis.data.items || []).some((a) => a.name === 'BuildingPlus')){
    loading.value = false;
    needApi.value = true;
    items.value = [];
    return { ok: false, message: '還沒有設定門禁主機網址' };
  }
  const result = await fetchFloorAccesses();
  loading.value = false;
  if(result.ok){
    items.value = result.data.floor || [];
    elevatorList.value = result.data.elevator || [];
    devices.value = result.data.device || [];
    schedules.value = result.data.schedule || [];
    ready.value = true;
  }else{
    loadError.value = `樓層設定載入失敗：${result.message}`;
  }
  return result;
}
// ── 新增、編輯 ──
const dialogVisible = ref(false);
const saving = ref(false);
const editingId = ref(null);
const formRef = ref(null);
// lifts：{ 裝置ID: [樓層代碼] }；controls：梯控卡機列
const form = reactive({ floor: 1, remark: '', lifts: {}, controls: [] });
// 已儲存、但不在目前電梯清單裡的樓層設定，儲存時原樣帶回，避免被整批覆寫清掉。
let keptLifts = [];
const rules = {
  floor: [
    { required: true, message: '請輸入樓層', trigger: 'change' },
    { validator: (_r, v, done) => done(items.value.some((i) => i.id !== editingId.value && Number(i.floor) === v) ? new Error('這個樓層已經有設定') : undefined), trigger: 'change' },
  ],
  remark: [{ required: true, whitespace: true, message: '請輸入說明', trigger: 'blur' }],
};
const addControl = () => form.controls.push(fillDefaults({ DeviceId: '', AccessMode: undefined, AccessScheduleId: '' }));
// ── 勾了電梯樓層就帶出那臺電梯的卡機列 ──
// 後端只保留「卡機列裡也有」的電梯樓層，漏加時會顯示儲存成功、但樓層被丟掉。
// auto：自動帶出、使用者沒改過的列。樓層全部取消時跟著收掉。
const isBlank = (value) => value === undefined || value === null || String(value).trim() === '';
const isIncomplete = (c) => isBlank(c.DeviceId) || isBlank(c.AccessMode) || isBlank(c.AccessScheduleId);
function syncLiftControl(deviceId){
  if(form.lifts[deviceId]?.length){
    if(!form.controls.some((c) => c.DeviceId === deviceId)) form.controls.push(fillDefaults({ DeviceId: deviceId, AccessMode: undefined, AccessScheduleId: '', auto: true }));
    return;
  }
  form.controls = form.controls.filter((c) => !(c.auto && c.DeviceId === deviceId));
}
function parseList(value){
  if(Array.isArray(value)) return value;
  try{
    const parsed = JSON.parse(value || '[]');
    return Array.isArray(parsed) ? parsed : [];
  }catch{
    return [];
  }
}
function resetForm(data){
  const saved = parseList(data?.floor_list);
  form.floor = data ? Number(data.floor) : 1;
  form.remark = data?.remark ?? '';
  form.lifts = Object.fromEntries(elevators.value.map((lift) => [lift.deviceId, [...(saved.find((s) => s.DeviceId === lift.deviceId)?.Floors || [])]]));
  keptLifts = saved.filter((s) => !elevators.value.some((lift) => lift.deviceId === s.DeviceId));
  // 後端查單筆時會在每列卡機附上 Floors，那不是卡機欄位，去掉。
  form.controls = parseList(data?.access_control_list).map((row) => {
    const control = { ...row };
    delete control.Floors;
    return control;
  });
  Object.keys(form.lifts).forEach(syncLiftControl); // 舊資料有勾樓層、卻沒有卡機列時也帶出來
}
// 點列表任一列開啟編輯；「操作」欄是刪除，點到旁邊的空白不開，免得按偏了跳出視窗。
// 在表格上拖曳選取文字(例如要複製內容)時也不開。
function handleRowClick(row, column){
  if(column?.columnKey === 'actions') return;
  if(window.getSelection()?.toString()) return;
  openDialog(row);
}
// 正在讀取某一筆的詳細資料時，那一列變淡，也不重複開。
const rowClass = ({ row }) => (openingId.value === row.id ? 'ds__row--opening' : '');
async function openDialog(row){
  if(openingId.value) return;
  let data = null;
  if(row){
    openingId.value = row.id;
    const result = await fetchFloorAccess(row.id);
    openingId.value = null;
    if(!result.ok){
      ElMessage.error(result.message);
      return;
    }
    data = result.data;
  }
  editingId.value = row?.id ?? null;
  resetForm(data);
  dialogVisible.value = true;
  await nextTick();
  formRef.value?.clearValidate();
}
async function handleSave(){
  if(saving.value) return;
  saving.value = true;
  try{
    const latest = await load(); // 用最新資料檢查樓層重複
    if(!latest.ok){
      ElMessage.error(`無法確認目前的樓層設定：${latest.message}`);
      return;
    }
    if(!(await formRef.value.validate().catch(() => false))) return;
    const ticked = elevators.value.filter((lift) => form.lifts[lift.deviceId]?.length);
    // 卡機列被移掉、樓層還勾著時補回來，先停下讓使用者看一眼，不直接儲存。
    const removed = ticked.filter((lift) => !form.controls.some((c) => c.DeviceId === lift.deviceId));
    if(removed.length){
      removed.forEach((lift) => syncLiftControl(lift.deviceId));
      ElMessage.warning(`已補回 ${removed.map((lift) => lift.name).join('、')} 的卡機列，確認後再儲存一次；不需要這臺電梯的話，請取消勾選它的樓層`);
      return;
    }
    const unfinished = ticked.filter((lift) => form.controls.some((c) => c.DeviceId === lift.deviceId && isIncomplete(c)));
    if(unfinished.length){
      ElMessage.warning(`請在下方「可通行的梯控卡機」選好 ${unfinished.map((lift) => lift.name).join('、')} 的通行模式和通行時間；不需要這臺電梯的話，請取消勾選它的樓層`);
      return;
    }
    if(form.controls.some(isIncomplete)){
      ElMessage.warning('梯控卡機的卡機、通行模式、通行時間都要選；不需要的列請移除');
      return;
    }
    const lifts = Object.entries(form.lifts)
      .filter(([, floors]) => floors.length)
      .map(([DeviceId, floors]) => ({ DeviceId, Floors: [...floors].sort((a, b) => a - b) }));
    const floorList = [...lifts, ...keptLifts];
    if(!floorList.length && !form.controls.length){
      ElMessage.warning('請至少勾選一個電梯樓層，或新增一臺梯控卡機');
      return;
    }
    const controls = form.controls.map((c) => {
      const control = { ...c, DeviceId: String(c.DeviceId).trim(), AccessScheduleId: String(c.AccessScheduleId).trim() };
      delete control.auto; // 只是畫面用的記號，不送後端
      return control;
    });
    const payload = {
      floor: form.floor,
      remark: form.remark.trim(),
      control_list: JSON.stringify(controls),
      floor_list: JSON.stringify(floorList),
    };
    const result = editingId.value ? await updateFloorAccess(editingId.value, payload) : await createFloorAccess(payload);
    if(!result.ok){
      ElMessage.error(result.message);
      return;
    }
    dialogVisible.value = false;
    ElMessage.success(`已儲存 ${floorName(payload.floor)} 的設定`);
    await load();
  }finally{
    saving.value = false;
  }
}
async function handleDelete(row){
  const name = floorName(row.floor);
  const confirmed = await ElMessageBox.confirm(`確定要刪除 ${name} 的設定嗎？`, '刪除樓層設定', { confirmButtonText: '刪除', cancelButtonText: '取消', type: 'warning' })
    .then(() => true, () => false);
  if(!confirmed) return;
  busyId.value = row.id;
  const result = await deleteFloorAccess(row.id);
  busyId.value = null;
  if(result.ok) ElMessage.success(`已刪除 ${name} 的設定`);
  else ElMessage.error(result.message);
  await load();
}
onMounted(load);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => dialogVisible.value, () => form, { busy: () => saving.value });
</script>
<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
.flr__device{
  margin: 0;
  line-height: 1.6;
}
.flr__lift{
  width: 100%;
  padding: 6px 12px 8px;
  margin: 0 0 10px;
  border: 1px solid #e5e7eb;
  border-radius: 6px;
}
.flr__lift legend{
  padding: 0 4px;
  font-size: 13px;
  color: #374151;
}
.flr__control{
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  width: 100%;
  margin-bottom: 8px;
}
.flr__device-id{
  flex: 1 1 240px;
}
.flr__mode{
  width: 140px;
}
.flr__schedule{
  flex: 1 1 200px;
  width: auto;
}
.flr__add{
  width: 100%;
}
</style>
