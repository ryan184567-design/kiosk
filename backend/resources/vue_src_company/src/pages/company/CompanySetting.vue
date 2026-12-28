<template>
  <div class="cs">
    <section class="cs-card">
      <h2 class="cs-title">訪客預約要不要先審核？</h2>
      <p class="cs-sub">套用於 {{ companyLabel() || '本公司' }}，點選另一種方式即可變更。</p>
      <el-alert v-if="loadError" :title="loadError" type="error" :closable="false" show-icon class="cs-alert" />

      <!-- 兩種方式並排，各自畫出預約會走的流程。讀到目前的設定才標示「目前使用中」。 -->
      <div class="cs-options" role="group" aria-label="審核方式">
        <button
          v-for="option in OPTIONS"
          :key="option.name"
          type="button"
          class="cs-option"
          :class="{ 'cs-option--active': isActive(option) }"
          :aria-pressed="isActive(option)"
          :disabled="!loaded || savingValue !== null"
          @click="choose(option.value)"
        >
          <span class="cs-option__head">
            <span class="cs-option__icon"><LineIcon :name="option.icon" /></span>
            <span class="cs-option__name">{{ option.name }}</span>
            <span v-if="isActive(option)" class="cs-option__tag"><LineIcon name="check" />目前使用中</span>
            <span v-else-if="savingValue === option.value" class="cs-option__saving">儲存中…</span>
          </span>
          <span class="cs-option__desc">{{ option.desc }}</span>
          <span class="cs-flow">
            <template v-for="(step, index) in option.steps" :key="step">
              <LineIcon v-if="index" name="chevron-right" class="cs-flow__sep" />
              <span class="cs-flow__step">{{ step }}</span>
            </template>
          </span>
        </button>
      </div>
      <p v-if="!loaded && !loadError" class="cs-pending">讀取目前設定中…</p>
    </section>

    <section class="cs-card">
      <h3 class="cs-subtitle">適用範圍</h3>
      <div class="cs-scope">
        <div>
          <h4 class="cs-scope__title cs-scope__title--on"><LineIcon name="check-circle" />依照上面的設定</h4>
          <ul class="cs-scope__list">
            <li>員工從公司入口新增、修改的預約</li>
            <li>訪客在訪客機的現場登記</li>
          </ul>
        </div>
        <div>
          <h4 class="cs-scope__title"><LineIcon name="info" />一律需要審核</h4>
          <ul class="cs-scope__list">
            <li>其他來源建立或修改的預約（例如大樓管理處代為登記）</li>
          </ul>
        </div>
      </div>
      <p class="cs-note">變更只影響之後新增或修改的預約；已經在「訪客審核」等待中的，仍然需要審核。</p>
    </section>
  </div>
</template>

<script setup>
/* *****************************************
File: CompanySetting.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-27
Description: 公司端口「審核設定」：公司管理員設定員工新增訪客預約是否需要審核。
Modified: Callum 2026-12-28 開關改成兩張可點選的卡片；適用範圍補上訪客機現場登記。
***************************************** */
import { onMounted, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { saveApprovalSetting } from '../../api/company';
import { applyCompany, company, companyLabel, loadCompany } from '../../stores/company';
import LineIcon from '../guest/components/LineIcon.vue';

const OPTIONS = [
  {
    value: true,
    name: '需要審核',
    icon: 'clipboard-check',
    desc: '公司管理員或審核者核准後，預約才生效。',
    steps: ['送出預約', '待審核', '人員核准', '已核准'],
    confirm: '開啟後，員工的預約和訪客機的現場登記，都要公司管理員或審核者核准。確定開啟嗎？',
  },
  {
    value: false,
    name: '免審核',
    icon: 'check-circle',
    desc: '送出後直接核准，不經過人工確認。',
    steps: ['送出預約', '已核准'],
    confirm: '關閉後，員工的預約和訪客機的現場登記都會直接核准，不會有人先確認。確定改為免審核嗎？',
  },
];

const approvalRequired = ref(true);
const loaded = ref(false);
const savingValue = ref(null); // 正在儲存的目標值；null 代表沒有在儲存
const loadError = ref('');

const isActive = (option) => loaded.value && approvalRequired.value === option.value;

// 點另一張卡片：先確認、送出，成功才切換。
async function choose(next){
  if(!loaded.value || savingValue.value !== null || next === approvalRequired.value) return;
  try{
    await ElMessageBox.confirm(
      OPTIONS.find((option) => option.value === next).confirm,
      '變更審核設定',
      { type: 'warning', confirmButtonText: '確定', cancelButtonText: '取消' },
    );
  }catch{
    return;
  }
  savingValue.value = next;
  const result = await saveApprovalSetting(next);
  savingValue.value = null;
  if(!result.ok){
    ElMessage.error(`儲存失敗：${result.message}`);
    return;
  }
  applyCompany(result.data);
  approvalRequired.value = next;
  ElMessage.success(next ? '已開啟審核' : '已改為免審核');
}

onMounted(async () => {
  const result = await loadCompany(true);
  if(!result.ok){
    loadError.value = `本公司資訊載入失敗：${result.message}`;
    return;
  }
  approvalRequired.value = company.approvalRequired;
  loaded.value = true;
});
</script>

<style scoped>
.cs{
  display: flex;
  flex-direction: column;
  gap: 16px;
  max-width: 960px;
}
.cs-card{
  padding: 24px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
}
.cs-title{
  margin: 0;
  font-size: 18px;
  color: #111827;
}
.cs-sub{
  margin: 6px 0 20px;
  font-size: 14px;
  color: #6b7280;
}
.cs-alert{
  margin-bottom: 16px;
}
.cs-options{
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.cs-option{
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 20px;
  font: inherit;
  color: #111827;
  text-align: left;
  cursor: pointer;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  transition: border-color var(--app-transition-duration) var(--app-transition-timing), background-color var(--app-transition-duration) var(--app-transition-timing), box-shadow var(--app-transition-duration) var(--app-transition-timing);
}
.cs-option:hover:not(:disabled):not(.cs-option--active){
  border-color: var(--el-color-primary-light-5);
  box-shadow: 0 4px 12px rgba(15, 35, 72, 0.08);
}
.cs-option:focus-visible{
  outline: 2px solid var(--el-color-primary);
  outline-offset: 2px;
}
.cs-option:disabled{
  cursor: default;
}
/* 用 box-shadow 加粗邊框，選取時內容不會跟著位移。 */
.cs-option--active{
  cursor: default;
  background: var(--el-color-primary-light-9);
  border-color: var(--el-color-primary);
  box-shadow: 0 0 0 1px var(--el-color-primary);
}
.cs-option__head{
  display: flex;
  gap: 12px;
  align-items: center;
}
.cs-option__icon{
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 42px;
  height: 42px;
  font-size: 15px;
  color: #6b7280;
  background: #f3f4f6;
  border-radius: 50%;
}
.cs-option--active .cs-option__icon{
  color: #fff;
  background: var(--el-color-primary);
}
.cs-option__name{
  font-size: 17px;
  font-weight: 700;
}
.cs-option__tag,.cs-option__saving{
  display: inline-flex;
  gap: 2px;
  align-items: center;
  margin-left: auto;
  font-size: 12px;
  color: var(--el-color-primary);
  white-space: nowrap;
}
.cs-option__saving{
  color: #6b7280;
}
.cs-option__desc{
  font-size: 14px;
  line-height: 1.7;
  color: #4b5563;
}
.cs-flow{
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: center;
  margin-top: auto;
}
.cs-flow__step{
  padding: 3px 10px;
  font-size: 12px;
  color: #374151;
  background: #f3f4f6;
  border-radius: 999px;
}
.cs-option--active .cs-flow__step{
  background: #fff;
}
.cs-flow__sep{
  font-size: 9px;
  color: #9ca3af;
}
.cs-pending{
  margin: 12px 0 0;
  font-size: 13px;
  color: #9ca3af;
}
.cs-subtitle{
  margin: 0 0 16px;
  font-size: 16px;
  color: #111827;
}
.cs-scope{
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.cs-scope__title{
  display: flex;
  gap: 4px;
  align-items: center;
  margin: 0 0 8px;
  font-size: 14px;
  color: #6b7280;
}
.cs-scope__title--on{
  color: var(--el-color-primary);
}
.cs-scope__list{
  padding-left: 25px;
  margin: 0;
  font-size: 14px;
  line-height: 1.9;
  color: #374151;
}
.cs-note{
  padding-top: 14px;
  margin: 16px 0 0;
  font-size: 13px;
  color: #6b7280;
  border-top: 1px solid #f0f0f0;
}
@media(max-width: 760px){
  .cs-options,.cs-scope{
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
