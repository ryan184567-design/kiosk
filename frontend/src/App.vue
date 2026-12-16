<script setup>
import { computed } from 'vue'
import zhTW from 'ant-design-vue/es/locale/zh_TW'
import enUS from 'ant-design-vue/es/locale/en_US'
import jaJP from 'ant-design-vue/es/locale/ja_JP'
import { currentLocale } from '@/i18n'
import { useIdleReset } from '@/composables/useIdleReset'
import { appConfig } from '@/config'
import OfflineOverlay from '@/components/OfflineOverlay.vue'
import AdScreensaver from '@/components/AdScreensaver.vue'
import VirtualKeyboard from '@/components/VirtualKeyboard.vue'

// 同一個前端提供兩種畫面：/staff 為櫃台螢幕（不顯示離線提示與廣告），其餘為訪客螢幕
const isVisitor = !location.pathname.startsWith('/staff')

const ANTD_LOCALES = { 'zh-TW': zhTW, en: enUS, ja: jaJP }
const antdLocale = computed(() => ANTD_LOCALES[currentLocale.value] || zhTW)

const theme = {
  token: {
    colorPrimary: '#1554c0',
    borderRadius: 10,
    fontSize: 16,
    fontFamily: "'Noto Sans TC', 'Microsoft JhengHei', 'PingFang TC', system-ui, sans-serif",
  },
}

// 無操作自動回首頁秒數（.env VITE_IDLE_SECONDS，見 src/config.js）
useIdleReset(appConfig.idleSeconds)
</script>

<template>
  <a-config-provider :locale="antdLocale" :theme="theme" :auto-insert-space-in-button="false">
    <router-view v-slot="{ Component, route }">
      <!-- 櫃台螢幕不需要換頁動畫 -->
      <transition :name="route.meta.staff ? 'none' : 'page'" mode="out-in">
        <component :is="Component" />
      </transition>
    </router-view>
    <template v-if="isVisitor">
      <!-- 觸控螢幕不接實體鍵盤：輸入框取得焦點時顯示螢幕鍵盤
           .env VITE_VIRTUAL_KEYBOARD=false 時不掛載，改由 Windows 觸控鍵盤輸入 -->
      <VirtualKeyboard v-if="appConfig.virtualKeyboard" />
      <!-- 網路中斷時暫停所有作業（src/composables/useConnectivity.js） -->
      <OfflineOverlay />
      <!-- 首頁閒置時播放廣告（.env VITE_AD_IDLE_SECONDS） -->
      <AdScreensaver :idle-seconds="appConfig.adIdleSeconds" />
    </template>
  </a-config-provider>
</template>
