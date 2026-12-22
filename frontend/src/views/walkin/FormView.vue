<script setup>
// 無預約 ④ 填寫訪客基本資料 → 送出登記（系統通知受訪公司）
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { message } from 'ant-design-vue'
import KioskLayout from '@/components/KioskLayout.vue'
import WalkInSteps from '@/components/WalkInSteps.vue'
import { apiErrorMessage, getVisitReasons, registerWalkIn } from '@/api/visitor'
import { visit } from '@/stores/visit'
import { debug, logWarning } from '@/utils/logger'

const router = useRouter()
const { t } = useI18n()
const formRef = ref()
const submitting = ref(false)

// 拜訪事由由 API 取得：{ id（送給後端的 visit_reason）, label?, key?（對應 i18n walkIn.purposes.*） }
const reasons = ref([])
const reasonsLoading = ref(true)

// 每次進入（含返回後重新進入）都是空白表單
visit.walkIn.form = null
const form = reactive({
  name: '',
  phone: '',
  email: '',
  company: '',
  purpose: undefined,
})

const reasonLabel = (r) => r.label || (r.key ? t(`walkIn.purposes.${r.key}`) : String(r.id))
const purposeOptions = computed(() => reasons.value.map((r) => ({ value: r.id, label: reasonLabel(r) })))

onMounted(async () => {
  try {
    reasons.value = await getVisitReasons()
  } catch (err) {
    logWarning('Flow', '④ 無預約：無法取得拜訪事由', err)
  } finally {
    reasonsLoading.value = false
  }
})

const rules = computed(() => {
  const required = { required: true, message: t('walkIn.required'), trigger: 'blur' }
  return {
    name: [required],
    phone: [required, { pattern: /^09\d{8}$/, message: t('walkIn.invalidPhone'), trigger: 'blur' }],
    email: [required, { type: 'email', message: t('walkIn.invalidEmail'), trigger: 'blur' }],
    company: [required],
    // 拜訪事由的值為數字 ID
    purpose: [{ ...required, type: 'number', trigger: 'change' }],
  }
})

/**
 * 離線模式：無法等受訪公司審核，本機已以離線單號建立預約（狀態為已通知），
 * 訪客改走有預約的報到流程（身份驗證 → 證件存放 → 同意書 → 列印訪客證），連線恢復後一併同步
 */
const startOfflineCheckIn = (r) => {
  visit.mode = 'appointment'
  visit.reservation = r
  visit.visitor = {
    name: r.visitorName,
    phone: r.phone,
    company: r.company,
    hostName: r.hostName,
    hostDept: r.hostDept || visit.walkIn.company?.name || '',
    guestCount: r.guestCount,
  }
  debug('Flow', `④ 無預約（離線）：已建立離線預約 ${r.reservationId}，直接進入報到`)
  router.replace('/identity')
}

const submit = async () => {
  try {
    await formRef.value.validate()
  } catch (err) {
    debug('Flow', '④ 無預約：表單驗證未通過', err?.errorFields?.map((f) => f.name.join('.')))
    return
  }
  submitting.value = true
  try {
    const reason = reasons.value.find((r) => r.id === form.purpose)
    // purposeKey / purposeLabel 供櫃台螢幕顯示拜訪事由
    visit.walkIn.form = { ...form, purposeKey: reason?.key || null, purposeLabel: reason ? reasonLabel(reason) : '' }
    debug('Flow', '④ 無預約：送出登記', visit.walkIn)
    visit.registration = await registerWalkIn({
      floor: visit.walkIn.floor,
      company: visit.walkIn.company,
      visitor: { ...form },
    })
    if (visit.registration.status === 'offline') {
      startOfflineCheckIn(visit.registration.reservation)
      return
    }
    debug('Flow', `④ 無預約：登記成功，登記編號 ${visit.registration.id}`)
    router.replace('/walk-in/done')
  } catch (err) {
    logWarning('Flow', '④ 無預約：登記失敗', err)
    message.error(apiErrorMessage(err, t('walkIn.submitFailed')))
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <KioskLayout back="/walk-in/company" :title="$t('walkIn.formTitle')">
    <WalkInSteps :current="2" />
    <div class="form panel">
      <div class="form__target">
        <span>{{ $t('walkIn.visitTo') }}</span>
        <strong>{{ visit.walkIn.floor?.label }}・{{ visit.walkIn.company?.name }}</strong>
      </div>

      <a-form
        ref="formRef"
        :model="form"
        :rules="rules"
        :label-col="{ flex: '130px' }"
        :wrapper-col="{ flex: 'auto' }"
        label-align="left"
        :colon="false"
        size="large"
        class="form__body"
      >
        <a-form-item :label="$t('walkIn.name')" name="name">
          <a-input v-model:value="form.name" :maxlength="30" autocomplete="off" />
        </a-form-item>
        <!-- data-keyboard：內建螢幕鍵盤類型（src/keyboard/target.js）
             inputmode：關閉內建鍵盤、改用 Windows 觸控鍵盤時的鍵盤類型 -->
        <a-form-item :label="$t('walkIn.phone')" name="phone">
          <a-input
            v-model:value="form.phone"
            data-keyboard="numeric"
            inputmode="tel"
            autocomplete="off"
            :maxlength="10"
            placeholder="0912345678"
          />
        </a-form-item>
        <a-form-item :label="$t('walkIn.email')" name="email">
          <a-input
            v-model:value="form.email"
            data-keyboard="email"
            inputmode="email"
            autocomplete="off"
            :maxlength="100"
            placeholder="name@example.com"
          />
        </a-form-item>
        <a-form-item :label="$t('walkIn.company')" name="company">
          <a-input
            v-model:value="form.company"
            autocomplete="off"
            :maxlength="50"
            :placeholder="$t('walkIn.companyPlaceholder')"
          />
        </a-form-item>
        <a-form-item :label="$t('walkIn.purpose')" name="purpose">
          <a-select
            v-model:value="form.purpose"
            :options="purposeOptions"
            :loading="reasonsLoading"
            :placeholder="$t('walkIn.purposePlaceholder')"
          />
        </a-form-item>
      </a-form>

      <a-button
        type="primary"
        size="large"
        block
        class="kiosk-btn"
        :loading="submitting"
        @click="submit"
      >
        {{ $t('walkIn.submit') }}
      </a-button>
    </div>
  </KioskLayout>
</template>

<style scoped>
.form {
  width: min(720px, 100%);
  padding: 24px 40px 28px;
  box-sizing: border-box;
}
.form__body :deep(.ant-form-item) {
  margin-bottom: 18px;
}
.form__target {
  display: flex;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 20px;
  padding: 14px 20px;
  font-size: 18px;
  background: var(--brand-light);
  border-radius: 12px;
}
.form__target span {
  color: var(--muted);
  white-space: nowrap;
}
.form__body :deep(.ant-form-item-label > label) {
  font-size: 18px;
  font-weight: 700;
}
.form__body :deep(.ant-input),
.form__body :deep(.ant-select-selector) {
  font-size: 20px !important;
}
.form__body :deep(.ant-input),
.form__body :deep(.ant-select-single.ant-select-lg .ant-select-selector) {
  height: 50px !important;
}
.form__body :deep(.ant-select-single.ant-select-lg .ant-select-selector .ant-select-selection-item),
.form__body
  :deep(.ant-select-single.ant-select-lg .ant-select-selector .ant-select-selection-placeholder) {
  line-height: 48px;
}
@media (max-width: 600px) {
  .form {
    padding: 20px;
  }
}
</style>
