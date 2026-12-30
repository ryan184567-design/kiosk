<template>
  <el-dialog :model-value="modelValue" :before-close="confirmClose" :title="ad ? '編輯廣告' : '新增廣告'" width="min(640px, 94vw)" destroy-on-close :close-on-press-escape="!saving" :show-close="!saving" @update:model-value="emit('update:modelValue', $event)" @closed="resetPreview">
    <el-form ref="formRef" :model="form" :rules="rules" label-position="top" scroll-to-error @submit.prevent="handleSave">
      <el-form-item label="素材(影像或影音)" prop="file" :required="!ad">
        <div class="advd__media">
          <div v-if="previewUrl" class="advd__preview">
            <img v-if="previewType === 'image'" :src="previewUrl" alt="素材預覽" />
            <p v-else-if="previewFailed" class="advd__nopreview">這個影音檔無法在這裡預覽，不影響儲存。</p>
            <video v-else :src="previewUrl" controls muted preload="metadata" @error="previewFailed = true"></video>
          </div>
          <div v-if="form.file || ad" class="advd__file">
            <span class="advd__filename" :title="fileName">{{ fileName }}</span>
            <span class="advd__filesize">{{ formatSize(form.file ? form.file.size : ad.file_size) }}</span>
            <el-button v-if="form.file" link type="danger" :disabled="saving" @click="removeFile">{{ ad ? '取消替換' : '移除' }}</el-button>
            <el-button v-else-if="!previewUrl" link type="primary" :loading="previewLoading" @click="loadCurrentPreview">{{ ad.media_type === 'video' ? '預覽影音' : '重新載入預覽' }}</el-button>
          </div>
          <el-upload ref="uploadRef" drag class="advd__upload" :accept="ACCEPT" :auto-upload="false" :show-file-list="false" :disabled="saving" :on-change="pickFile">
            <i class="fa-solid fa-cloud-arrow-up advd__upload-icon" aria-hidden="true"></i>
            <div>把檔案拖到這裡，或<em>點選{{ form.file || ad ? '更換素材' : '選擇檔案' }}</em></div>
          </el-upload>
          <p class="advd__hint">影像 jpg、png、gif、webp({{ MAX_IMAGE_MB }} MB 內)；影音 mp4、webm({{ MAX_VIDEO_MB }} MB 內)。</p>
        </div>
      </el-form-item>
      <el-form-item label="廣告名稱" prop="title">
        <el-input v-model="form.title" :maxlength="TITLE_MAX" show-word-limit placeholder="例如 週年慶活動" />
      </el-form-item>
      <div class="advd__row">
        <el-form-item label="播放秒數" prop="duration">
          <el-input-number v-model="form.duration" :min="1" :max="DURATION_MAX" :precision="0" :value-on-clear="null" controls-position="right" :placeholder="mediaType === 'video' ? '完整長度' : '10'" class="advd__duration" />
          <p class="advd__hint">{{ mediaType === 'video' ? '影音留空＝完整播放。' : '影像留空＝顯示 10 秒。' }}</p>
        </el-form-item>
        <el-form-item label="啟用" prop="is_enabled">
          <el-switch v-model="form.is_enabled" />
          <p class="advd__hint">停用後訪客機不會播放。</p>
        </el-form-item>
      </div>
      <h4 class="advd__section">播放時間<span>選填，不填代表不限制；有填的條件要同時符合才會播</span></h4>
      <el-form-item label="有效期間">
        <el-date-picker v-model="dayRange" type="daterange" single-panel value-format="YYYY-MM-DD" format="YYYY/MM/DD" range-separator="–" start-placeholder="開始日期(不限)" end-placeholder="結束日期(不限)" class="advd__dates" />
        <p class="advd__hint">
          {{ periodHint }}
          <el-button v-if="oneSided" link type="primary" @click="dayRange = null">清除</el-button>
        </p>
      </el-form-item>
      <el-form-item label="每日播放時段">
        <TimeRangePicker v-model="form.daily" />
        <p class="advd__hint">{{ dailyHint }}</p>
      </el-form-item>
      <el-form-item label="播放星期" prop="weekdays">
        <el-checkbox-group v-model="form.weekdays" class="advd__week">
          <el-checkbox v-for="day in WEEKDAYS" :key="day.value" :value="day.value">{{ day.label }}</el-checkbox>
        </el-checkbox-group>
        <p class="advd__hint">都不勾或全部勾選＝每天。</p>
      </el-form-item>
      <el-form-item label="指定訪客機" prop="kiosk_ids">
        <el-select v-model="form.kiosk_ids" multiple filterable allow-create default-first-option :reserve-keyword="false" placeholder="全部訪客機" no-data-text="輸入訪客機編號後按 Enter" class="advd__kiosks" @change="normalizeKiosks">
          <el-option v-for="id in knownKiosks" :key="id" :label="id" :value="id" />
        </el-select>
        <p class="advd__hint">只想在特定訪客機播放時，輸入編號後按 Enter(例如 KIOSK-01)。</p>
      </el-form-item>
    </el-form>
    <template #footer>
      <span v-if="saving && form.file" class="advd__uploading">素材上傳中，檔案大時需要一些時間，請不要關閉頁面。</span>
      <el-button :disabled="saving" @click="emit('update:modelValue', false)">取消</el-button>
      <el-button type="primary" :loading="saving" @click="handleSave">{{ ad ? '儲存' : '新增' }}</el-button>
    </template>
  </el-dialog>
</template>
<script setup>
/* *****************************************
File: AdvertisementDialog.vue
Author: Callum
Date: 2026-12-04
Description: 廣告管理的新增／編輯視窗(選擇素材與預覽、名稱、播放秒數、啟用、有效期間、每日時段、星期、指定訪客機)。沒有設計稿，依現有 API 規劃。
***************************************** */
// 後端 API 分兩支：修改播放設定(PUT)與替換素材(POST …/file)。編輯時有換素材的話先上傳素材(比較容易失敗，失敗時什麼都還沒改)，
// 成功後再存播放設定。大小與格式的限制照後端 Advertisement model，這裡先擋，免得大檔傳完才被拒絕。
// 影片預覽用的是 blob: 網址：正式環境的 CSP 目前沒有放行 media-src blob:，影片會顯示「無法預覽」，圖片不受影響。
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { createAdvertisement, fetchAdvertisementBlobUrl, replaceAdvertisementFile, updateAdvertisement } from '../../../api/advertisement';
import TimeRangePicker from './TimeRangePicker.vue';
import { useDiscardGuard } from '../../../components/useDiscardGuard';
const props = defineProps({
  modelValue: { type: Boolean, default: false },
  ad: { type: Object, default: null }, // 正在編輯的廣告；null＝新增
  knownKiosks: { type: Array, default: () => [] }, // 其他廣告用過的訪客機編號，給下拉選
});
const emit = defineEmits(['update:modelValue', 'saved', 'replaced']); // replaced：素材換掉了(帶廣告 id)，列表要重抓縮圖
const TITLE_MAX = 100;
const DURATION_MAX = 3600;
const MAX_IMAGE_MB = 10;
const MAX_VIDEO_MB = 300;
const TYPES = { 'image/jpeg': 'image', 'image/png': 'image', 'image/gif': 'image', 'image/webp': 'image', 'video/mp4': 'video', 'video/webm': 'video' };
const ACCEPT = Object.keys(TYPES).join(',');
const KIOSK_PATTERN = /^[A-Za-z0-9_-]{1,32}$/;
const WEEKDAYS = ['一', '二', '三', '四', '五', '六', '日'].map((name, i) => ({ value: i + 1, label: `週${name}` }));
const formRef = ref(null);
const uploadRef = ref(null);
const saving = ref(false);
const form = reactive(emptyForm());
function emptyForm(){
  return { file: null, title: '', duration: null, is_enabled: true, start_at: null, end_at: null, daily: null, weekdays: [], kiosk_ids: [] };
}
const mediaType = computed(() => (form.file ? TYPES[form.file.type] : props.ad?.media_type) || 'image');
const fileName = computed(() => form.file?.name ?? props.ad?.original_name ?? '');
// ── 有效期間：點兩個日期，早的是開始、晚的是結束。開始日 00:00 起、結束日 23:59 止；
// 日期沒改的那一端保留原本的時間(別處用 API 設定過幾點幾分的，不會因為開視窗儲存就被改掉)。
const keepTime = (day, original, time) => (original?.startsWith(day) ? original : `${day} ${time}`);
const dayRange = computed({
  get: () => (form.start_at && form.end_at ? [form.start_at.slice(0, 10), form.end_at.slice(0, 10)] : null),
  set: (range) => {
    form.start_at = range ? keepTime(range[0], props.ad?.start_at, '00:00:00') : null;
    form.end_at = range ? keepTime(range[1], props.ad?.end_at, '23:59:59') : null;
  },
});
// 後端允許只設一邊；日期區間欄位顯示不出來，所以用下面的說明文字呈現，並提供清除。沒有重新選就照原樣保留。
const oneSided = computed(() => Boolean(form.start_at) !== Boolean(form.end_at));
const showTime = (value) => value.slice(0, 16).replace(/-/g, '/');
const periodHint = computed(() => {
  const { start_at: start, end_at: end } = form;
  if(start && end) return `${showTime(start)} 起，到 ${showTime(end)} 止。`;
  if(start) return `目前是 ${showTime(start)} 起，沒有結束時間。`;
  if(end) return `目前沒有開始時間，到 ${showTime(end)} 止。`;
  return '點兩個日期，早的是開始、晚的是結束(只播一天就同一天點兩次)。';
});
// ── 每日時段：form.daily 是 [開始, 結束]，照使用者點的順序；後端以「開始比結束晚」代表跨日，直接照送。
const dailyHint = computed(() => {
  if(!form.daily) return '第一下點開始時間、第二下點結束時間；不選＝全天。';
  const [start, end] = form.daily;
  return end < start ? `每天 ${start} 播到隔天 ${end}。` : `每天 ${start} 到 ${end} 播放。`;
});
// 素材是跨欄位條件(新增才必填)，只在按下儲存時檢查。
function check(test){
  return [{ validator: (_rule, _value, done) => { const message = test(); done(message ? new Error(message) : undefined); }, trigger: 'submit' }];
}
const rules = {
  file: check(() => (!props.ad && !form.file ? '請選擇素材檔案' : '')),
  title: [{ required: true, whitespace: true, message: '請輸入廣告名稱', trigger: 'blur' }],
  kiosk_ids: [{ validator: (_rule, value, done) => done(value.every((id) => KIOSK_PATTERN.test(id)) ? undefined : new Error('訪客機編號只能用英文、數字、「-」「_」，最多 32 字')), trigger: 'change' }],
};
// ── 素材預覽 ──
const previewUrl = ref('');
const previewType = ref('image');
const previewFailed = ref(false);
const previewLoading = ref(false);
// 換素材、關閉視窗後，比較慢回來的舊預覽要丟掉。
let previewSeq = 0;
function setPreview(url, type){
  if(previewUrl.value) URL.revokeObjectURL(previewUrl.value);
  previewUrl.value = url;
  previewType.value = type;
  previewFailed.value = false;
}
function resetPreview(){
  previewSeq += 1;
  previewLoading.value = false;
  setPreview('', 'image');
}
async function loadCurrentPreview(){
  const ad = props.ad;
  if(!ad) return;
  const seq = ++previewSeq;
  previewLoading.value = true;
  const result = await fetchAdvertisementBlobUrl(ad.id);
  if(seq !== previewSeq){
    if(result.ok) URL.revokeObjectURL(result.data);
    return;
  }
  previewLoading.value = false;
  if(!result.ok){
    ElMessage.warning(result.message);
    return;
  }
  setPreview(result.data, ad.media_type);
}
function pickFile(uploadFile){
  uploadRef.value?.clearFiles();
  const file = uploadFile.raw;
  const type = TYPES[file?.type];
  if(!type){
    ElMessage.error('不支援的檔案格式，只能上傳 jpg、png、gif、webp 影像或 mp4、webm 影音');
    return;
  }
  const limit = type === 'image' ? MAX_IMAGE_MB : MAX_VIDEO_MB;
  if(file.size > limit * 1024 * 1024){
    ElMessage.error(`${type === 'image' ? '影像' : '影音'}不可超過 ${limit} MB(這個檔案是 ${formatSize(file.size)})`);
    return;
  }
  form.file = file;
  previewSeq += 1;
  previewLoading.value = false;
  setPreview(URL.createObjectURL(file), type);
  formRef.value?.clearValidate('file');
  // 新增時還沒取名字，先帶檔名(去掉副檔名)。
  if(!props.ad && !form.title.trim()){
    form.title = file.name.replace(/\.[^.]+$/, '').slice(0, TITLE_MAX);
    formRef.value?.clearValidate('title');
  }
}
function removeFile(){
  form.file = null;
  resetPreview();
  if(props.ad?.media_type === 'image') loadCurrentPreview();
}
function formatSize(bytes){
  if(!bytes) return '';
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}
// 打開視窗時填入資料。現有的影像直接載入預覽；影音檔可能很大，按「預覽影音」才下載。
watch(() => props.modelValue, async (open) => {
  if(!open) return;
  const ad = props.ad;
  Object.assign(form, emptyForm(), ad ? {
    title: ad.title,
    duration: ad.duration ?? null,
    is_enabled: Boolean(ad.is_enabled),
    start_at: ad.start_at,
    end_at: ad.end_at,
    daily: ad.daily_start && ad.daily_end ? [ad.daily_start, ad.daily_end] : null,
    weekdays: [...(ad.weekdays || [])],
    kiosk_ids: [...(ad.kiosk_ids || [])],
  } : {});
  resetPreview();
  if(ad?.media_type === 'image') loadCurrentPreview();
  await nextTick();
  formRef.value?.clearValidate();
});
onBeforeUnmount(resetPreview);
// 訪客機編號一律大寫(後端也會轉)，輸入完就讓畫面看到實際會存的樣子，同一臺打兩次只留一個。
function normalizeKiosks(ids){
  form.kiosk_ids = [...new Set(ids.map((id) => id.trim().toUpperCase()).filter(Boolean))];
}
// ── 儲存 ──
// 播放設定：沒填的一律送 null(修改時代表清除，新增時 api 層會略過)。
function settings(){
  const kiosks = form.kiosk_ids;
  const [dailyStart, dailyEnd] = form.daily || [null, null];
  return{
    title: form.title.trim(),
    duration: form.duration ?? null,
    is_enabled: form.is_enabled,
    start_at: form.start_at || null,
    end_at: form.end_at || null,
    daily_start: dailyStart,
    daily_end: dailyEnd,
    weekdays: form.weekdays.length && form.weekdays.length < WEEKDAYS.length ? [...form.weekdays].sort((a, b) => a - b) : null,
    kiosk_ids: kiosks.length ? kiosks : null,
  };
}
async function handleSave(){
  if(saving.value) return;
  const valid = await formRef.value.validate().catch(() => false);
  if(!valid) return;
  saving.value = true;
  try{
    if(!props.ad){
      const result = await createAdvertisement({ file: form.file, ...settings() });
      if(!result.ok){
        ElMessage.error(result.message);
        return;
      }
      finish(`已新增廣告 ${form.title.trim()}`);
      return;
    }
    const replaced = Boolean(form.file);
    if(replaced){
      const uploaded = await replaceAdvertisementFile(props.ad.id, form.file);
      if(!uploaded.ok){
        ElMessage.error(uploaded.message);
        return;
      }
      form.file = null;
      emit('replaced', props.ad.id);
    }
    const result = await updateAdvertisement(props.ad.id, settings());
    if(!result.ok){
      ElMessage.error(replaced ? `素材已經換成新的，但播放設定沒有儲存：${result.message}` : result.message);
      if(replaced) emit('saved');
      return;
    }
    finish(`已儲存廣告 ${form.title.trim()}`);
  }finally{
    saving.value = false;
  }
}
function finish(message){
  ElMessage.success(message);
  emit('saved');
  emit('update:modelValue', false);
}
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmClose = useDiscardGuard(() => props.modelValue, () => [form, form.file?.name], { busy: () => saving.value });
</script>
<style scoped>
.advd__media{
  width: 100%;
}
.advd__preview{
  display: flex;
  align-items: center;
  justify-content: center;
  height: 220px;
  margin-bottom: 8px;
  overflow: hidden;
  background: #111827;
  border-radius: 8px;
}
.advd__preview img,.advd__preview video{
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}
.advd__nopreview{
  margin: 0;
  font-size: 14px;
  color: #d1d5db;
}
.advd__file{
  display: flex;
  gap: 10px;
  align-items: center;
  margin-bottom: 8px;
}
.advd__filename{
  min-width: 0;
  overflow: hidden;
  color: #1f2937;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.advd__filesize{
  flex: none;
  font-size: 13px;
  color: #6b7280;
}
.advd__upload :deep(.el-upload-dragger){
  padding: 14px;
  line-height: 1.6;
  transition: border-color var(--app-transition-duration) var(--app-transition-timing);
}
.advd__upload em{
  font-style: normal;
  color: var(--el-color-primary);
}
.advd__upload-icon{
  margin-bottom: 4px;
  font-size: 24px;
  color: var(--el-color-primary);
}
.advd__hint{
  width: 100%;
  margin: 4px 0 0;
  font-size: 13px;
  line-height: 1.5;
  color: #6b7280;
}
.advd__row{
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.advd__duration{
  width: 160px;
}
.advd__section{
  padding-top: 14px;
  margin: 0 0 14px;
  font-size: 15px;
  color: #111827;
  border-top: 1px solid #e5e7eb;
}
.advd__section span{
  margin-left: 10px;
  font-size: 13px;
  font-weight: 400;
  color: #6b7280;
}
/* 日期區間的寬度由 Element Plus 的 CSS 變數決定，直接寫 width 會被蓋掉。 */
.el-form-item :deep(.advd__dates.el-date-editor--daterange){
  --el-date-editor-daterange-width: 100%;
  width: 100%;
}
.advd__week{
  width: 100%;
}
.advd__week :deep(.el-checkbox){
  margin-right: 18px;
}
.advd__kiosks{
  width: 100%;
}
.advd__uploading{
  margin-right: 12px;
  font-size: 13px;
  color: #6b7280;
}
</style>
