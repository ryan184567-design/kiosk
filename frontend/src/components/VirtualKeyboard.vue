<script setup>
// 訪客螢幕的螢幕鍵盤：現場為觸控螢幕、不接實體鍵盤，任何輸入框取得焦點時自動從畫面下方升起
// 鍵盤類型由輸入框的 data-keyboard / inputmode 決定（見 src/keyboard/target.js）
// 按鍵不會搶走輸入框的焦點（pointerdown / mousedown 取消預設行為），游標與選取範圍維持在輸入框
import { computed, markRaw, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { currentLocale } from '@/i18n'
import { columnsOf, rowsOf } from '@/keyboard/layouts'
import { createComposer, isTone, isZhuyin } from '@/keyboard/zhuyin'
import {
  clearText,
  deleteBackward,
  insertText,
  isKeyboardTarget,
  layoutOf,
  nextTarget,
  suppressNativeKeyboard,
} from '@/keyboard/target'

const { t } = useI18n()
const router = useRouter()

const target = shallowRef(null)
const layout = ref('text')
const mode = ref('zh') // zh | en | sym
const textMode = ref('zh') // 文字鍵盤最近使用的語言，從符號頁返回時使用
const shift = ref('') // '' | once | lock
const visible = computed(() => !!target.value)

const composer = createComposer()
const rows = computed(() => rowsOf(layout.value, mode.value, textMode.value))
const columns = computed(() => columnsOf(layout.value))
const hasNext = ref(false)

const defaultTextMode = () => (currentLocale.value === 'zh-TW' ? 'zh' : 'en')

// ── 開啟 / 關閉 ──
let closeTimer = null

function open(el) {
  clearTimeout(closeTimer)
  if (target.value === el) return
  composer.clear()
  target.value = markRaw(el)
  layout.value = layoutOf(el)
  shift.value = layout.value === 'alnum' ? 'lock' : ''
  mode.value = layout.value === 'text' ? textMode.value : 'en'
  hasNext.value = !!nextTarget(el)
  nextTick(scrollTargetIntoView)
}

function close() {
  composer.clear()
  target.value = null
}

// 焦點離開輸入框（點畫面其他地方）時收起；稍微延後，避免鍵盤收起造成版面位移，讓這次點擊點錯位置
function onFocusOut() {
  clearTimeout(closeTimer)
  closeTimer = setTimeout(() => {
    if (!isKeyboardTarget(document.activeElement)) close()
  }, 200)
}

function onFocusIn(e) {
  if (isKeyboardTarget(e.target)) open(e.target)
}

// 點擊輸入框（取得焦點之前）就先關閉作業系統的觸控鍵盤
function onPointerDown(e) {
  if (isKeyboardTarget(e.target)) suppressNativeKeyboard(e.target)
}

// ── 鍵盤高度：讓頁面與對話框避開鍵盤，並把輸入框捲到可見位置 ──
const rootRef = ref()
let resizeObserver = null
let keyboardHeight = 0

function setKeyboardHeight(px) {
  keyboardHeight = px
  document.documentElement.style.setProperty('--kb-height', `${px}px`)
  document.body.classList.toggle('kb-open', px > 0)
}

// 輸入框被鍵盤擋住時才捲動頁面：放在鍵盤上方可見區域的上方 1/3 處，下方的內容（例如搜尋結果）也看得到
// （對話框已由 global.css 移到鍵盤上方置中，不需捲動）
function scrollTargetIntoView() {
  requestAnimationFrame(() => {
    const el = target.value
    if (!el || el.closest('.ant-modal-wrap')) return
    const visibleHeight = window.innerHeight - keyboardHeight
    const rect = el.getBoundingClientRect()
    const margin = 16
    if (rect.top >= margin && rect.bottom <= visibleHeight - margin) return
    window.scrollBy({ top: rect.top - (visibleHeight / 3 - rect.height / 2), behavior: 'smooth' })
  })
}

watch(rootRef, (el) => {
  resizeObserver?.disconnect()
  if (!el) return setKeyboardHeight(0)
  resizeObserver = new ResizeObserver(() => {
    setKeyboardHeight(el.offsetHeight)
    scrollTargetIntoView()
  })
  resizeObserver.observe(el)
})

// ── 按鍵 ──
const isLetter = (ch) => /^[a-z]$/.test(ch)
const keyLabel = (ch) => (shift.value && isLetter(ch) ? ch.toUpperCase() : ch)

function type(text) {
  if (target.value) insertText(target.value, text)
}

function pressChar(ch) {
  if (mode.value === 'zh' && isZhuyin(ch)) {
    // 已打完聲調又繼續打注音：先送出第一個候選字，再開始下一個字
    if (composer.complete.value && !isTone(ch)) commitFirst()
    composer.input(ch)
    return
  }
  type(keyLabel(ch))
  if (shift.value === 'once') shift.value = ''
}

function commit(char) {
  type(char)
  composer.clear()
}

/** 送出第一個候選字；沒有候選字時放棄這次組字 */
function commitFirst() {
  const first = composer.candidates.value[0]
  if (first) commit(first)
  else composer.clear()
}

function backspace() {
  if (composer.composing.value) composer.backspace()
  else if (target.value) deleteBackward(target.value)
}

function pressFn(key) {
  const el = target.value
  switch (key.fn) {
    case 'backspace':
      return backspace()
    case 'space':
      return composer.composing.value ? commitFirst() : type(' ')
    case 'text':
      return type(key.text)
    case 'clear':
      composer.clear()
      return el && clearText(el)
    case 'shift':
      shift.value = shift.value === '' ? 'once' : shift.value === 'once' ? 'lock' : ''
      return
    case 'mode':
      if (composer.composing.value) commitFirst()
      mode.value = key.to
      if (key.to !== 'sym') textMode.value = key.to
      return
    case 'next': {
      if (composer.composing.value) commitFirst()
      const next = el && nextTarget(el)
      return next ? next.focus() : el?.blur()
    }
  }
}

function fnLabel(key) {
  switch (key.fn) {
    case 'backspace':
      return '⌫'
    case 'shift':
      return '⇧'
    case 'space':
      return t('keyboard.space')
    case 'text':
      return key.text
    case 'clear':
      return t('keyboard.clear')
    case 'mode':
      return t(`keyboard.${key.to}`)
    case 'next':
      return hasNext.value ? t('keyboard.next') : t('keyboard.done')
  }
  return ''
}

function keyClass(key) {
  if (typeof key === 'string') return { 'vkb__key--tone': mode.value === 'zh' && isTone(key) }
  return {
    'vkb__key--fn': true,
    'vkb__key--primary': key.fn === 'next',
    'is-on': key.fn === 'shift' && shift.value,
    'is-lock': key.fn === 'shift' && shift.value === 'lock',
  }
}

// 長按 ⌫ 連續刪除；連續刪除後放開時不再觸發 click
let repeatDelay = null
let repeatTimer = null
let repeated = false

function startRepeat(key) {
  if (key.fn !== 'backspace') return
  repeated = false
  repeatDelay = setTimeout(() => {
    repeated = true
    repeatTimer = setInterval(backspace, 80)
  }, 450)
}
function stopRepeat() {
  clearTimeout(repeatDelay)
  clearInterval(repeatTimer)
}

function onKeyClick(key) {
  if (typeof key === 'string') return pressChar(key)
  if (key.fn === 'backspace' && repeated) return (repeated = false)
  pressFn(key)
}

// ── 候選字分頁 ──
const PAGE_SIZE = 10
const page = ref(0)
const pageCount = computed(() => Math.ceil(composer.candidates.value.length / PAGE_SIZE))
const pageCandidates = computed(() =>
  composer.candidates.value.slice(page.value * PAGE_SIZE, (page.value + 1) * PAGE_SIZE),
)
watch(composer.candidates, () => (page.value = 0))

const hide = () => target.value?.blur()

// ── 全域事件 ──
let removeAfterEach = null

onMounted(() => {
  document.addEventListener('focusin', onFocusIn)
  document.addEventListener('focusout', onFocusOut)
  document.addEventListener('pointerdown', onPointerDown, true)
  // 換頁時收起鍵盤
  removeAfterEach = router.afterEach(() => {
    target.value?.blur()
    close()
  })
})
onBeforeUnmount(() => {
  document.removeEventListener('focusin', onFocusIn)
  document.removeEventListener('focusout', onFocusOut)
  document.removeEventListener('pointerdown', onPointerDown, true)
  removeAfterEach?.()
  resizeObserver?.disconnect()
  clearTimeout(closeTimer)
  stopRepeat()
  setKeyboardHeight(0)
})

// 切換介面語言時，文字鍵盤預設語言跟著改（中文 → 注音，其他 → 英文）
watch(currentLocale, () => (textMode.value = defaultTextMode()), { immediate: true })
</script>

<template>
  <transition name="vkb">
    <div
      v-if="visible"
      ref="rootRef"
      class="vkb"
      :class="`vkb--${layout}`"
      :style="{ '--cols': columns }"
      @pointerdown.prevent
      @mousedown.prevent
    >
      <div class="vkb__inner">
        <div class="vkb__bar">
          <template v-if="mode === 'zh'">
            <span class="vkb__compose" :class="{ 'is-empty': !composer.composing.value }">
              {{ composer.display.value || '　' }}
            </span>
            <div class="vkb__candidates">
              <template v-if="composer.composing.value">
                <button
                  v-for="c in pageCandidates"
                  :key="c"
                  class="vkb__candidate"
                  @click="commit(c)"
                >
                  {{ c }}
                </button>
                <span v-if="!composer.candidates.value.length" class="vkb__tip">
                  {{ $t('keyboard.noCandidates') }}
                </span>
              </template>
              <span v-else class="vkb__tip">{{ $t('keyboard.hint') }}</span>
            </div>
            <template v-if="pageCount > 1">
              <button class="vkb__page" :disabled="page === 0" @click="page--">‹</button>
              <button class="vkb__page" :disabled="page >= pageCount - 1" @click="page++">›</button>
            </template>
          </template>
          <span v-else class="vkb__spacer" />
          <button class="vkb__hide" @click="hide">{{ $t('keyboard.hide') }} ▾</button>
        </div>

        <div class="vkb__keys">
          <div v-for="(row, r) in rows" :key="`${layout}-${mode}-${r}`" class="vkb__row">
            <button
              v-for="(key, k) in row"
              :key="k"
              class="vkb__key"
              :class="keyClass(key)"
              :style="{ '--w': typeof key === 'string' ? 1 : key.w || 1 }"
              @click="onKeyClick(key)"
              @pointerdown="typeof key !== 'string' && startRepeat(key)"
              @pointerup="stopRepeat"
              @pointerleave="stopRepeat"
              @pointercancel="stopRepeat"
            >
              {{ typeof key === 'string' ? keyLabel(key) : fnLabel(key) }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </transition>
</template>

<style scoped>
.vkb {
  --gap: 8px;
  --kb-width: min(1180px, calc(100vw - 32px));
  --key-h: clamp(48px, 6.4vh, 70px);
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  /* 高於 Ant Design 對話框（1000）與訊息（1010），低於離線提示（1500）與廣告（2000） */
  z-index: 1200;
  padding: 12px 16px 16px;
  background: #e9eef6;
  border-top: 1px solid var(--line);
  box-shadow: 0 -10px 30px rgba(16, 41, 90, 0.16);
  touch-action: manipulation;
  user-select: none;
}
.vkb--numeric {
  --kb-width: min(520px, calc(100vw - 32px));
}
.vkb__inner {
  width: var(--kb-width);
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: var(--gap);
}

/* 組字與候選字列 */
.vkb__bar {
  height: var(--key-h);
  display: flex;
  align-items: center;
  gap: var(--gap);
}
.vkb__compose {
  min-width: 120px;
  height: 100%;
  padding: 0 14px;
  display: grid;
  place-items: center;
  font-size: 28px;
  font-weight: 700;
  color: var(--brand-dark);
  background: #fff;
  border: 2px solid var(--brand);
  border-radius: 10px;
  box-sizing: border-box;
}
.vkb__compose.is-empty {
  border-color: var(--line);
}
.vkb__candidates {
  flex: 1;
  min-width: 0;
  height: 100%;
  display: flex;
  align-items: center;
  gap: 6px;
  overflow: hidden;
}
.vkb__candidate {
  flex: 0 0 auto;
  min-width: calc(var(--key-h) * 0.95);
  height: 100%;
  font-size: 30px;
  color: var(--text);
  background: #fff;
  border: 1px solid var(--line);
  border-radius: 10px;
  cursor: pointer;
}
.vkb__candidate:active {
  background: var(--brand-light);
}
.vkb__tip {
  padding-left: 6px;
  font-size: 17px;
  color: var(--muted);
}
.vkb__spacer {
  flex: 1;
}
.vkb__page,
.vkb__hide {
  height: 100%;
  padding: 0 18px;
  font-size: 18px;
  font-weight: 600;
  color: var(--text);
  background: #d5deec;
  border: none;
  border-radius: 10px;
  cursor: pointer;
}
.vkb__page {
  width: var(--key-h);
  padding: 0;
  font-size: 30px;
}
.vkb__page:disabled {
  opacity: 0.35;
}

/* 按鍵：寬度以一般按鍵為單位，--cols 為一列最多幾個一般按鍵 */
.vkb__keys {
  --unit: calc((var(--kb-width) - (var(--cols) - 1) * var(--gap)) / var(--cols));
  display: flex;
  flex-direction: column;
  gap: var(--gap);
}
.vkb__row {
  display: flex;
  justify-content: center;
  gap: var(--gap);
}
.vkb__key {
  width: calc(var(--unit) * var(--w) + var(--gap) * (var(--w) - 1));
  height: var(--key-h);
  padding: 0;
  font-size: 26px;
  color: var(--text);
  background: #fff;
  border: none;
  border-radius: 10px;
  box-shadow: 0 2px 0 #c3cfe2;
  cursor: pointer;
  transition:
    background 0.1s,
    transform 0.08s;
}
.vkb__key:active {
  background: #dbe8fd;
  transform: translateY(2px);
  box-shadow: none;
}
.vkb__key--tone {
  color: #c2410c;
  font-weight: 700;
}
.vkb__key--fn {
  font-size: 20px;
  font-weight: 600;
  background: #d5deec;
}
.vkb__key--fn.is-on {
  color: #fff;
  background: var(--brand);
}
.vkb__key--fn.is-lock {
  box-shadow: inset 0 -4px 0 #ffd666;
}
.vkb__key--primary {
  color: #fff;
  background: var(--brand);
  box-shadow: 0 2px 0 var(--brand-dark);
}
.vkb__key--primary:active {
  background: var(--brand-dark);
}

.vkb-enter-active,
.vkb-leave-active {
  transition: transform 0.2s ease;
}
.vkb-enter-from,
.vkb-leave-to {
  transform: translateY(100%);
}
</style>
