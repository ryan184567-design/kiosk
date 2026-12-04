<script setup>
// 廣告輪播（待機畫面）：訪客螢幕停在首頁、無操作 idleSeconds 秒後全螢幕播放廣告，點一下畫面即回到首頁
//   - 只播放目前時段符合 schedule 的廣告，依 order 由小到大輪播（每換一則重新判斷時段）
//   - 圖片顯示 duration 秒（未設定時 DEFAULT_IMAGE_SECONDS）；影片 duration 為空時播放完整長度
//   - 沒有可播放的廣告時不顯示（維持首頁）；素材都載入失敗時停止，等下一次閒置再試
//   - 斷網時素材仍由本機服務提供，可照常播放（顯示在離線提示之上，點掉後仍可看到離線提示）
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { playableAds, useAdPlaylist, adPlaylist } from '@/composables/useAdPlaylist'
import { debug } from '@/utils/logger'

const props = defineProps({
  /** 首頁閒置多久開始播放（秒），0 = 不播放 */
  idleSeconds: { type: Number, default: 30 },
})

const DEFAULT_IMAGE_SECONDS = 10
const EVENTS = ['pointerdown', 'keydown', 'touchstart']

useAdPlaylist()
const route = useRoute()

const active = ref(false)
const current = ref(null)
const playKey = ref(0) // 同一則重播（只有一則時）也要重建 <video>
let idleTimer = null
let itemTimer = null
let errors = 0

// ── 閒置計時 ──

function restartIdle() {
  clearTimeout(idleTimer)
  if (active.value || !props.idleSeconds || route.path !== '/') return
  idleTimer = setTimeout(tryStart, props.idleSeconds * 1000)
}

function tryStart() {
  if (route.path !== '/') return
  if (!playableAds().length) return restartIdle() // 目前沒有可播放的廣告：稍後再檢查
  debug('Ads', '首頁閒置，開始播放廣告')
  errors = 0
  current.value = null
  active.value = true
  next()
}

function stop() {
  clearTimeout(itemTimer)
  active.value = false
  current.value = null
  restartIdle()
}

const onUserActivity = () => {
  if (!active.value) restartIdle()
}

// ── 輪播 ──

function next() {
  clearTimeout(itemTimer)
  if (!active.value) return
  const list = playableAds()
  if (!list.length) return stop()
  const curOrder = current.value ? Number(current.value.order) : -Infinity
  const item = list.find((i) => Number(i.order) > curOrder) || list[0]
  current.value = item
  playKey.value += 1
  const seconds = Number(item.duration) > 0 ? Number(item.duration) : item.mediaType === 'image' ? DEFAULT_IMAGE_SECONDS : 0
  // 影片沒有 duration：等 ended 事件
  if (seconds) itemTimer = setTimeout(next, seconds * 1000)
}

const onLoaded = () => {
  errors = 0
}
function onMediaError() {
  errors += 1
  debug('Ads', `廣告素材載入失敗：#${current.value?.id}「${current.value?.title}」`)
  // 全部素材都失敗：停止，避免無限快速切換
  if (errors >= Math.max(playableAds().length, 1)) return stop()
  next()
}

// 播放清單更新：目前這則已不在清單（被撤下）時立即換下一則
watch(
  () => adPlaylist.items,
  (items) => {
    if (active.value && current.value && !items.some((i) => i.src === current.value.src)) next()
  },
)

// 離開首頁（例如櫃台操作、程式換頁）時停止播放
watch(
  () => route.path,
  () => {
    if (active.value) stop()
    else restartIdle()
  },
)
watch(() => props.idleSeconds, restartIdle)

onMounted(() => {
  EVENTS.forEach((e) => window.addEventListener(e, onUserActivity, { passive: true }))
  restartIdle()
})
onBeforeUnmount(() => {
  clearTimeout(idleTimer)
  clearTimeout(itemTimer)
  EVENTS.forEach((e) => window.removeEventListener(e, onUserActivity))
})

// 點畫面或按鍵（例如掃描器輸入）即關閉。用 click 而非 pointerdown 關閉，避免同一下點擊穿透到底下首頁的按鈕
const onKeydown = () => active.value && stop()
onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <transition name="ads">
    <div v-if="active" class="ads" @click="stop">
      <transition name="ads-item" mode="out-in">
        <template v-if="current">
          <img
            v-if="current.mediaType === 'image'"
            :key="`${playKey}-img`"
            class="ads__media"
            :src="current.src"
            :alt="current.title"
            draggable="false"
            @load="onLoaded"
            @error="onMediaError"
          />
          <video
            v-else
            :key="`${playKey}-video`"
            class="ads__media"
            :src="current.src"
            autoplay
            muted
            playsinline
            disablepictureinpicture
            @playing="onLoaded"
            @ended="next"
            @error="onMediaError"
          />
        </template>
      </transition>
      <p class="ads__hint">{{ $t('ads.touchToStart') }}</p>
    </div>
  </transition>
</template>

<style scoped>
.ads {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  background: #000;
  cursor: pointer;
  user-select: none;
}
.ads__media {
  width: 100%;
  height: 100%;
  object-fit: contain;
  pointer-events: none;
}
.ads__hint {
  position: absolute;
  left: 50%;
  bottom: 32px;
  margin: 0;
  padding: 10px 28px;
  font-size: clamp(16px, 1.8vw, 22px);
  font-weight: 700;
  letter-spacing: 2px;
  color: #fff;
  background: rgba(0, 0, 0, 0.45);
  border-radius: 999px;
  transform: translateX(-50%);
  animation: ads-blink 2.4s ease-in-out infinite;
}
@keyframes ads-blink {
  0%,
  100% {
    opacity: 0.95;
  }
  50% {
    opacity: 0.45;
  }
}
.ads-enter-active,
.ads-leave-active {
  transition: opacity 0.4s;
}
.ads-enter-from,
.ads-leave-to {
  opacity: 0;
}
.ads-item-enter-active,
.ads-item-leave-active {
  transition: opacity 0.5s;
}
.ads-item-enter-from,
.ads-item-leave-to {
  opacity: 0;
}
</style>
