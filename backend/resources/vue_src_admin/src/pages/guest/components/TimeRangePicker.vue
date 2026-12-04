<template>
  <div class="trp">
    <el-popover ref="popoverRef" trigger="click" placement="bottom-start" :width="420" @hide="reset">
      <template #reference>
        <button type="button" class="trp__box" :class="{ 'trp__box--empty': !modelValue }">
          <i class="fa-regular fa-clock trp__icon" aria-hidden="true"></i>
          <span class="trp__value">{{ modelValue ? modelValue[0] : '開始時間(全天)' }}</span>
          <span class="trp__dash">–</span>
          <span class="trp__value">{{ modelValue ? endLabel(modelValue[0], modelValue[1]) : '結束時間(全天)' }}</span>
        </button>
      </template>
      <p class="trp__tip" :class="{ 'trp__tip--warn': sameTime }">{{ tip }}</p>
      <div class="trp__grid">
        <button v-for="time in options" :key="time" type="button" class="trp__time" :class="timeClass(time)" @click="pick(time)" @mouseenter="hover = time" @focus="hover = time">{{ time }}</button>
      </div>
    </el-popover>
    <el-button v-if="modelValue" link type="primary" @click="emit('update:modelValue', null)">清除</el-button>
  </div>
</template>
<script setup>
/* *****************************************
File: TimeRangePicker.vue
Author: Callum
Date: 2026-12-04
Description: 時間區間選擇：第一下是開始時間、第二下是結束時間；結束比開始早代表跨日(顯示「隔日)。值是 [開始, 結束](HH:mm)或 null。
***************************************** */
import { computed, ref } from 'vue';
const props = defineProps({
  modelValue: { type: Array, default: null },
});
const emit = defineEmits(['update:modelValue']);
// 每 30 分鐘一個，加上 23:59；目前的值如果是其他分鐘數(例如別處用 API 設定的 08:15)也要列出來。
const HALF_HOURS = [...Array.from({ length: 48 }, (_, i) => `${String(Math.floor(i / 2)).padStart(2, '0')}:${i % 2 ? '30' : '00'}`), '23:59'];
const options = computed(() => [...new Set([...HALF_HOURS, ...(props.modelValue || [])])].sort());
const popoverRef = ref(null);
const first = ref(null); // 已經點的第一個時間
const hover = ref(null);
const sameTime = ref(false);
const endLabel = (start, end) => (end < start ? `隔日 ${end}` : end);
// 點了第一個之後，跟著滑鼠預覽區間；否則顯示目前的值。
const shown = computed(() => (first.value ? [first.value, hover.value ?? first.value] : props.modelValue || []));
const tip = computed(() => {
  if(sameTime.value) return '開始和結束要選不同的時間';
  if(!first.value) return '第一下是開始時間，第二下是結束時間';
  if(hover.value && hover.value !== first.value) return `${first.value} – ${endLabel(first.value, hover.value)}`;
  return `開始 ${first.value}，請點結束時間(比開始早代表隔天)`;
});
// 區間中間的時間上底色；跨日時是「開始之後到午夜」加上「午夜到隔天結束」兩段。
function timeClass(time){
  const [from, to] = shown.value;
  const between = to < from ? time > from || time < to : time > from && time < to;
  return { 'trp__time--end': time === from || time === to, 'trp__time--between': between };
}
function reset(){
  first.value = null;
  hover.value = null;
  sameTime.value = false;
}
function pick(time){
  if(!first.value){
    first.value = time;
    hover.value = time;
    return;
  }
  if(time === first.value){
    sameTime.value = true;
    return;
  }
  emit('update:modelValue', [first.value, time]);
  reset();
  popoverRef.value?.hide();
}
</script>
<style scoped>
.trp{
  display: flex;
  gap: 10px;
  align-items: center;
  width: 100%;
}
.trp__box{
  display: flex;
  flex: 1;
  gap: 8px;
  align-items: center;
  min-width: 0;
  height: 32px;
  padding: 0 11px;
  font: inherit;
  color: #374151;
  cursor: pointer;
  background: #fff;
  border: 1px solid #dcdfe6;
  border-radius: 4px;
  transition: border-color var(--app-transition-duration) var(--app-transition-timing);
}
.trp__box:hover,.trp__box:focus-visible{
  border-color: var(--el-color-primary);
}
.trp__box--empty{
  color: #a8abb2;
}
.trp__icon{
  color: #a8abb2;
}
.trp__value{
  flex: 1;
  text-align: center;
}
.trp__dash{
  color: #6b7280;
}
.trp__tip{
  margin: 0 0 8px;
  font-size: 13px;
  color: #4b5563;
}
.trp__tip--warn{
  color: var(--el-color-danger);
}
.trp__grid{
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 2px;
}
.trp__time{
  padding: 5px 0;
  font: inherit;
  font-size: 13px;
  color: #374151;
  cursor: pointer;
  background: transparent;
  border: 0;
  border-radius: 4px;
  transition: background-color var(--app-transition-duration) var(--app-transition-timing), color var(--app-transition-duration) var(--app-transition-timing);
}
.trp__time:hover{
  background: var(--el-color-primary-light-8);
}
.trp__time--between{
  background: var(--el-color-primary-light-9);
}
.trp__time--end,.trp__time--end:hover{
  color: #fff;
  background: var(--el-color-primary);
}
</style>
