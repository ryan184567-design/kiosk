<template>
  <div class="config-editor">
    <LoadErrorAlert v-if="loadError" class="config-editor__error" :message="loadError" @retry="loadConfigs" />
    <el-empty v-if="!loading && !loadError && items.length === 0" :description="emptyText" />

    <!-- 一個設定一列：左邊名稱、右邊欄位。只有一個輸入框的表單按 Enter 會整頁送出，所以擋掉 submit。 -->
    <el-form v-else v-loading="loading" class="config-editor__form" label-width="160px" label-position="left" @submit.prevent>
      <el-form-item v-for="row in items" :key="row.id" :label="textOf(row)?.label ?? row.cfg_title">
        <div class="config-editor__control">
          <span v-if="textOf(row)?.before">{{ textOf(row).before }}</span>
          <!-- 見 17.2：單選下拉（enum 由 cfg_option、dic 由字典）的選項已隨
               GET /api/system-configs 的 options 欄位自動帶出，不用另外
               呼叫字典 API。字典無可用選項時顯示提示。 -->
          <el-select
            v-if="isSelectType(row, false)"
            v-model="row._value"
            :placeholder="row.options.length ? '請選擇' : '（選項來源不存在或為空）'"
          >
            <el-option v-for="opt in row.options" :key="opt.value" :label="optionLabel(opt)" :value="opt.value" />
          </el-select>
          <el-select
            v-else-if="isSelectType(row, true)"
            v-model="row._value"
            multiple
            :placeholder="row.options.length ? '請選擇（可多選）' : '（選項來源不存在或為空）'"
          >
            <el-option v-for="opt in row.options" :key="opt.value" :label="optionLabel(opt)" :value="opt.value" />
          </el-select>
          <el-switch v-else-if="row.cfg_type === 'bool'" v-model="row._value" active-value="1" inactive-value="0" />
          <el-input-number
            v-else-if="row.cfg_type === 'int'"
            v-model="row._value"
            :min="textOf(row)?.min"
            :precision="0"
            :value-on-null="null"
          />
          <el-input-number
            v-else-if="row.cfg_type === 'float'"
            v-model="row._value"
            :precision="numericOption(row.cfg_option)"
            :value-on-null="null"
          />
          <el-date-picker
            v-else-if="row.cfg_type === 'date' || row.cfg_type === 'datetime'"
            v-model="row._value"
            :type="row.cfg_type === 'datetime' ? 'datetime' : 'date'"
            :format="pickerFormat(row)"
            :value-format="pickerFormat(row)"
          />
          <el-time-picker
            v-else-if="row.cfg_type === 'time'"
            v-model="row._value"
            :format="pickerFormat(row)"
            :value-format="pickerFormat(row)"
          />
          <el-color-picker v-else-if="row.cfg_type === 'color'" v-model="row._value" />
          <el-input
            v-else-if="row.cfg_type === 'password'"
            v-model="row._value"
            type="password"
            show-password
            autocomplete="new-password"
            :placeholder="row.has_value ? '（已設定，留白＝不更改）' : ''"
          />
          <el-input
            v-else-if="row.cfg_type === 'textarea' || row.cfg_type === 'json'"
            v-model="row._value"
            type="textarea"
            :rows="row.cfg_style?.rows || 3"
          />
          <!-- image 類型：選檔與裁切只先暫存在畫面上，按「儲存」才送到上傳／裁切端點(見 saveImage)。 -->
          <div v-else-if="row.cfg_type === 'image'" class="config-editor__image-cell">
            <el-image
              v-if="row._preview || row.cfg_value"
              :src="row._preview || row.cfg_value"
              fit="contain"
              class="config-editor__image-preview"
            />
            <div v-else class="config-editor__image-placeholder">尚未上傳</div>
            <div class="config-editor__image-meta">
              <span class="config-editor__image-spec">{{ imageSpecText(row) }}</span>
              <div class="config-editor__image-actions">
                <el-button size="small" :disabled="saving" @click="triggerUpload(row)">上傳圖片</el-button>
                <el-button size="small" :disabled="saving || (!row.has_value && !row._file)" @click="openCropDialog(row)">編輯圖片</el-button>
              </div>
              <span v-if="hasPendingImage(row)" class="config-editor__pending">新圖片尚未儲存</span>
            </div>
          </div>
          <el-input v-else v-model="row._value" :maxlength="numericOption(row.cfg_option) ?? undefined" />
          <span v-if="textOf(row)?.after">{{ textOf(row).after }}</span>
        </div>
        <p v-if="textOf(row)?.hint" class="config-editor__hint">{{ textOf(row).hint }}</p>
      </el-form-item>
    </el-form>

    <div v-if="items.length" class="config-editor__footer">
      <el-button type="primary" :loading="saving" :disabled="items.length === 0" @click="handleSaveAll">儲存</el-button>
      <el-button :disabled="saving || items.length === 0" @click="handleReset">重設</el-button>
      <span v-if="isDirty" class="config-editor__dirty">有尚未儲存的變更</span>
    </div>

    <input ref="uploadInputRef" type="file" accept="image/*" style="display: none" @change="onFileSelected" />
    <ImageCropDialog
      v-model="cropDialogVisible"
      :config-id="cropRow?.id"
      :spec="cropRow?.image_spec"
      :file="cropRow?._file"
      :params="cropRow?._crop"
      @cropped="handleCropped"
    />
  </div>
</template>

<script setup>
/* *****************************************
File: SystemConfigEditor.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-13
Description: 系統環境設定的可複用編輯區塊，見 README 17.4。只吃一個
`module`（cfg_module）prop，自己抓資料、自己存檔，不依賴外層怎麼安排
版面——核心系統設定頁（SystemConfigList.vue）用它拼出橫向分頁，外掛
設定畫面（見 README 6.10）也直接掛一個實例、換一個 module 就能用同一套
型別渲染／驗證邏輯，不用為外掛另外刻一份表單。
Modified: Callum 2026-12-29 圖片不再選了就生效，和其他欄位一樣按「儲存」才套用；加「重設」。
***************************************** */

import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { authFetch, fetchSiteCode } from '../stores/auth';
import ImageCropDialog from './ImageCropDialog.vue';
import LoadErrorAlert from '../pages/guest/components/LoadErrorAlert.vue';

const props = defineProps({
  module: { type: String, required: true },
  emptyText: { type: String, default: '此模組尚無設定項' }, // 沒有任何設定項時的說明
  exclude: { type: Array, default: () => [] }, // 不在這裡顯示的 cfg_name(別處已經有操作入口)
});

const items = ref([]);
const loading = ref(false);
const loadError = ref('');
const saving = ref(false);

// 畫面上自訂的欄位文字(Callum 2026-12-29)：名稱、前後接的字(念起來就知道在設什麼)、說明。
// 鍵是「模組.代碼」；沒列在這裡的照 cfg_title 顯示。
const FIELD_TEXT = {
  'site_basic.site_status': {
    label: '網站狀態',
    hint: '選「維護中」時，前臺網頁會改顯示維護頁；子站後臺和公司入口仍可正常使用。',
  },
  'guest.leave_remind_minutes': {
    label: '離場提醒',
    before: '離場前',
    after: '分鐘提醒',
    hint: '訪客預定離場時間前幾分鐘，列入通知鈴鐺和儀表板的「即將結束」。超過預定時間仍未離場，一律列為「已超時」。',
    min: 0,
  },
};

function textOf(row) {
  return FIELD_TEXT[`${props.module}.${row.cfg_name}`];
}

function optionLabel(opt) {
  // enum 的 label 就是值本身，dic 的 label 是字典的中文名稱；只顯示 label，
  // 字典代碼(例如 1、0)是程式用的，不給使用者看。
  return opt.label;
}

// cfg_option 在 string/textarea/int 是最大長度、float 是小數位數，
// 沒設或不合法回 null（呼叫端自行決定 fallback）。
function numericOption(option) {
  const num = Number(option);

  return option !== null && option !== '' && Number.isFinite(num) ? num : null;
}

// 見 17.2：enum/multi/dic/dic_multi 的選項都由後端自動帶出，唯一的差別
// 只在單選／多選。multi/dic_multi 的 cfg_value 是 JSON 陣列字串，v-model
// 用陣列，儲存時再轉回 JSON 字串（見 parseMultiValue／serializeValue）。
function isSelectType(row, multiple) {
  const singleTypes = ['enum', 'dic'];
  const multiTypes = ['multi', 'dic_multi'];

  return multiple ? multiTypes.includes(row.cfg_type) : singleTypes.includes(row.cfg_type);
}

function parseMultiValue(rawValue) {
  if (typeof rawValue !== 'string' || rawValue === '') {
    return [];
  }

  try {
    const parsed = JSON.parse(rawValue);

    return Array.isArray(parsed) ? parsed : [];
  } catch (e) {
    return [];
  }
}

// 見 17.1：cfg_option 的格式字串慣例是 PHP 風格 token（YYYY/MM/dd、
// HH:ii:ss），Element Plus 的 format/value-format 走 Day.js token，這裡做
// 對應轉換（dd→DD、ii→mm，其餘常見 token 兩邊寫法相同）；沒設格式時依
// 類型回預設格式。
function pickerFormat(row) {
  const defaults = { date: 'YYYY/MM/DD', datetime: 'YYYY/MM/DD HH:mm:ss', time: 'HH:mm:ss' };

  return (
    String(row.cfg_option ?? '').replace(/ii/g, 'mm').replace(/dd/g, 'DD')
    || defaults[row.cfg_type]
    || 'YYYY/MM/DD HH:mm:ss'
  );
}

async function loadConfigs() {
  loading.value = true;
  loadError.value = '';
  items.value.forEach(clearPendingImage);

  try {
    const res = await authFetch(`/api/system-configs?module=${encodeURIComponent(props.module)}`);
    const body = await res.json();

    if (!body.status) {
      loadError.value = body.error_message || '載入設定失敗';

      return;
    }

    // password 類型後端一律回空字串＋has_value 旗標（見
    // SystemConfigController::present），不把已存的密碼／金鑰明文吐回
    // 前端；has_value 讓輸入欄位顯示「已設定」提示，使用者留白送出＝不更動
    // 既有值，不是把它清空（見 handleSaveAll 過濾邏輯）。
    items.value = body.data.items.filter((item) => !props.exclude.includes(item.cfg_name)).map((item) => {
      const row = { ...item, _value: isSelectType(item, true) ? parseMultiValue(item.cfg_value) : (item.cfg_value ?? '') };
      row._saved = comparableValue(row);
      row._savedValue = copyValue(row._value); // 「重設」要還原成這個值
      Object.assign(row, { _file: null, _crop: null, _preview: '' }); // 圖片暫存：選的檔案、裁切參數、預覽網址

      return row;
    });
  } catch {
    loadError.value = '載入設定失敗，請確認網路後重試';
  } finally {
    loading.value = false;
  }
}

function serializeValue(row) {
  return isSelectType(row, true) ? JSON.stringify(row._value ?? []) : String(row._value ?? '');
}

// 判斷有沒有改過(Callum 2026-12-28)：輸入元件掛載時可能把字串轉成數字、把空值轉成關閉，
// 直接比字串會誤判成「改過了」，所以依類型轉成同一種寫法再比。
function comparableValue(row) {
  if (row.cfg_type === 'bool') return row._value === '1' ? '1' : '0';

  if (row.cfg_type === 'int' || row.cfg_type === 'float') {
    return row._value === '' || row._value === null || row._value === undefined ? '' : String(Number(row._value));
  }

  return serializeValue(row);
}

const copyValue = (value) => (Array.isArray(value) ? [...value] : value);
const hasPendingImage = (row) => Boolean(row._file || row._crop);

// 丟掉還沒儲存的圖片；檔案預覽用的 blob 網址要收回。
function clearPendingImage(row) {
  if (row._preview?.startsWith('blob:')) URL.revokeObjectURL(row._preview);
  Object.assign(row, { _file: null, _crop: null, _preview: '' });
}

// 密碼留白代表不更改。
const isDirty = computed(() => items.value.some((row) => {
  if (row.cfg_type === 'image') return hasPendingImage(row);
  if (row.cfg_type === 'password') return Boolean(row._value);

  return comparableValue(row) !== row._saved;
}));

// 重設：回到上次儲存的內容，不重新向後端讀取。
function handleReset() {
  for (const row of items.value) {
    if (row.cfg_type === 'image') clearPendingImage(row);
    else row._value = copyValue(row._savedValue);
  }
}

// 沒改過直接放行；改過就問，回傳 true 代表可以丟掉。
async function confirmDiscard() {
  if (!isDirty.value) return true;

  try {
    await ElMessageBox.confirm('設定有尚未儲存的變更，離開後會遺失。', '尚未儲存', {
      type: 'warning',
      confirmButtonText: '放棄變更',
      cancelButtonText: '繼續編輯',
    });

    return true;
  } catch {
    return false;
  }
}

// 重新整理網頁、關閉分頁時由瀏覽器跳出提醒(文字由瀏覽器決定)。
function handleBeforeUnload(event) {
  if (!isDirty.value) return;
  event.preventDefault();
  event.returnValue = '';
}

onMounted(() => window.addEventListener('beforeunload', handleBeforeUnload));
onBeforeUnmount(() => {
  window.removeEventListener('beforeunload', handleBeforeUnload);
  items.value.forEach(clearPendingImage);
});

defineExpose({ confirmDiscard });

// image 類型：選檔後只在畫面預覽，按「儲存」才上傳。
const uploadInputRef = ref(null);
let uploadTargetRow = null;

function triggerUpload(row) {
  uploadTargetRow = row;
  uploadInputRef.value.value = '';
  uploadInputRef.value.click();
}

// 後端上傳時才會檢查格式與大小；這裡先照同一份規格擋掉，免得按了儲存才知道。
const IMAGE_MIMES = { png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', webp: 'image/webp', gif: 'image/gif' };

function imageFileProblem(file, spec) {
  const formats = spec?.allowed_formats ?? Object.keys(IMAGE_MIMES);

  if (!formats.some((format) => IMAGE_MIMES[format] === file.type)) return `只能上傳 ${formats.join('／').toUpperCase()} 圖片`;
  if (spec?.max_kb && file.size > spec.max_kb * 1024) return `圖片太大，上限 ${spec.max_kb} KB`;

  return '';
}

function onFileSelected(event) {
  const file = event.target.files[0];
  const row = uploadTargetRow;

  if (!file || !row) {
    return;
  }

  const problem = imageFileProblem(file, row.image_spec);

  if (problem) {
    ElMessage.error(problem);

    return;
  }

  clearPendingImage(row);
  row._file = file;
  row._preview = URL.createObjectURL(file);
}

function applyImage(row, data) {
  row.cfg_value = data.cfg_value;
  row.has_value = true;
  if (data.image_spec) row.image_spec = data.image_spec;
}

// 先上傳新檔案，再套用裁切；哪一步失敗就保留那一步，下次按儲存再試。
async function saveImage(row) {
  try {
    if (row._file) {
      const formData = new FormData();
      formData.append('image', row._file);

      // 不手動帶 Content-Type：交給瀏覽器自己補上 multipart 的 boundary
      // 參數，手動設定反而會漏掉 boundary 導致後端解析不到檔案。
      const res = await authFetch(`/api/system-configs/${row.id}/image`, { method: 'POST', body: formData });
      const body = await res.json();

      if (!body.status) {
        ElMessage.error(`${row.cfg_title}上傳失敗：${body.error_message || '請稍後再試'}`);

        return false;
      }

      applyImage(row, body.data);
      row._file = null;
    }

    if (row._crop) {
      const res = await authFetch(`/api/system-configs/${row.id}/image/crop`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(row._crop),
      });
      const body = await res.json();

      if (!body.status) {
        ElMessage.error(`${row.cfg_title}裁切失敗：${body.error_message || '請稍後再試'}`);

        return false;
      }

      applyImage(row, body.data);
    }

    clearPendingImage(row);

    return true;
  } catch {
    ElMessage.error(`${row.cfg_title}儲存失敗，請稍後再試`);

    return false;
  }
}

const cropDialogVisible = ref(false);
const cropRow = ref(null);

// 見 17.5：image 類型的規格由後端正規化後放在 image_spec，這裡只負責顯示成
// 一行摘要（例如「300×200　PNG　透明背景　填滿輸出」），讓管理員上傳前就知道
// 要準備什麼尺寸／格式的圖；實際縮圖參數一律以後端設定項為準。
function imageSpecText(row) {
  const spec = row.image_spec;

  if (! spec) {
    return '';
  }

  const format = spec.format === 'jpeg' ? 'JPG' : String(spec.format).toUpperCase();
  const background = spec.transparent ? '透明背景' : `背景 ${spec.background}`;
  const mode = spec.mode === 'cover' ? '填滿輸出' : '完整保留＋補背景';

  return `${spec.width}×${spec.height}　${format}　${background}　${mode}`;
}

function openCropDialog(row) {
  cropRow.value = row;
  cropDialogVisible.value = true;
}

function handleCropped(params, previewUrl) {
  const row = cropRow.value;

  if (!row) {
    return;
  }

  row._crop = params;

  if (previewUrl) {
    if (row._preview.startsWith('blob:')) URL.revokeObjectURL(row._preview);
    row._preview = previewUrl;
  }

  ElMessage.info('已套用裁切，按「儲存」後生效');
}

// 這個模組自己的整批儲存，不影響其他分頁／其他外掛的設定模組，見上方
// 說明——每個 SystemConfigEditor 實例都是獨立、自給自足的儲存單位。
async function handleSaveAll() {
  saving.value = true;

  try {
    // password 類型留白＝不更改（見 SystemConfigService::updateValue），
    // 直接不送出這幾筆，避免後端收到空字串又要判斷「是不是真的要改」；
    // image 類型不走整批儲存，見下面的 saveImage。
    const toSave = items.value
      .filter((row) => row.cfg_type !== 'image')
      .filter((row) => row.cfg_type !== 'password' || row._value !== '');
    const requestItems = toSave.map((row) => ({ id: row.id, value: serializeValue(row) }));
    const images = items.value.filter((row) => row.cfg_type === 'image' && hasPendingImage(row));
    // 以送出當下的內容當「已儲存」：等回應的期間又改的，仍算未儲存。
    const sent = new Map(toSave.map((row) => [row.id, { saved: comparableValue(row), value: copyValue(row._value) }]));

    if (requestItems.length === 0 && images.length === 0) {
      ElMessage.info('沒有變更需要儲存');

      return;
    }

    if (requestItems.length) {
      const res = await authFetch('/api/system-configs/batch', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ items: requestItems }),
      });
      const body = await res.json();

      if (!body.status) {
        ElMessage.error(body.error_message || '儲存失敗');

        return;
      }

      const byId = new Map(body.data.items.map((item) => [item.id, item]));

      for (const row of items.value) {
        if (byId.has(row.id)) {
          const updated = byId.get(row.id);

          row.cfg_value = updated.cfg_value;
          row.has_value = updated.has_value;
          row._saved = sent.get(row.id).saved;
          row._savedValue = sent.get(row.id).value;
          // 密碼存好就清空輸入欄位(留白＝不更改)。
          if (row.cfg_type === 'password') row._value = row._savedValue = '';
        }
      }
    }

    let allSaved = true;

    for (const row of images) {
      if (!(await saveImage(row))) allSaved = false;
    }

    // 頁面設定存完就把站名、主題色、Logo、頁尾套到目前畫面，不用重新整理網頁。
    if (props.module === 'site_basic') await fetchSiteCode();

    if (allSaved) ElMessage.success('已儲存');
  } finally {
    saving.value = false;
  }
}

watch(() => props.module, loadConfigs);
onMounted(loadConfigs);
</script>

<style scoped>
.config-editor__error {
  margin-bottom: 16px;
}

.config-editor__form {
  min-height: 80px;
}

.config-editor__control {
  display: flex;
  gap: 10px;
  align-items: center;
  width: 100%;
}

/* 欄位寬度依內容長短，不撐滿整列。 */
.config-editor__control > :deep(.el-input),
.config-editor__control > :deep(.el-select),
.config-editor__control > :deep(.el-date-editor) {
  width: 360px;
  max-width: 100%;
}

.config-editor__control > :deep(.el-textarea) {
  width: 560px;
  max-width: 100%;
}

.config-editor__control > :deep(.el-input-number) {
  width: 140px;
}

.config-editor__hint {
  width: 100%;
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.config-editor__footer {
  display: flex;
  gap: 8px;
  padding-top: 16px;
  border-top: 1px solid var(--el-border-color-lighter);
}

.config-editor__dirty {
  align-self: center;
  font-size: 13px;
  color: var(--el-color-warning);
}

.config-editor__image-cell {
  display: flex;
  align-items: center;
  gap: 8px;
}

.config-editor__image-meta {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.config-editor__image-spec {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.config-editor__image-actions {
  display: flex;
  gap: 8px;
}

.config-editor__pending {
  font-size: 12px;
  color: var(--el-color-warning);
}

.config-editor__image-preview {
  width: 72px;
  height: 48px;
  border-radius: 4px;
  border: 1px solid var(--el-border-color);
  flex-shrink: 0;
  background: repeating-conic-gradient(#f8fafc 0% 25%, #e2e8f0 0% 50%) 50% / 12px 12px;
}

.config-editor__image-placeholder {
  width: 48px;
  height: 48px;
  border-radius: 4px;
  border: 1px dashed var(--el-border-color);
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  color: var(--el-text-color-placeholder);
  text-align: center;
}
</style>
