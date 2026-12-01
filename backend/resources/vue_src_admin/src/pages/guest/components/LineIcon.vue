<template>
  <!-- 外層用 <i>：原本寫給圖示字型的樣式（.xxx i 的顏色、寬度、間距）可以直接沿用 -->
  <i class="line-icon" aria-hidden="true">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
      <path v-for="d in icon.s" :key="d" :d="d" />
      <path v-for="d in icon.f" :key="d" :d="d" fill="currentColor" stroke="none" />
    </svg>
  </i>
</template>
<script setup>
/* *****************************************
File: LineIcon.vue
Author: Callum
Date: 2026-11-27
Description: 依設計稿繪製的 SVG 圖示（Font Awesome Free 沒有對應的樣式）。大小是字級的 1.5 倍，路徑在 lineIcons.js。
***************************************** */
import { computed } from 'vue';
import { LINE_ICONS } from './lineIcons';

const props = defineProps({
  // lineIcons.js 裡的名稱。
  name: { type: String, required: true },
});
const icon = computed(() => LINE_ICONS[props.name] || {});
</script>
<style scoped>
.line-icon{
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 1.5em;
  height: 1.5em;
  font-style: normal;
  line-height: 1;
  vertical-align: middle;
}
.line-icon svg{
  flex-shrink: 0;
  width: 1.5em;
  height: 1.5em;
}
</style>
<style>
/* Element Plus 的 el-icon 會把裡面的 svg 壓成 1em，日期欄位的圖示要放大一點才跟設計稿一樣。 */
.el-icon .line-icon{
  width: 1em;
  height: 1em;
}
.el-icon .line-icon svg{
  width: 1.3em;
  height: 1.3em;
}
</style>
