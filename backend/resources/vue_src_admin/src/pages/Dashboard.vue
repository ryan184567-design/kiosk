<template>
  <div class="dashboard">
    <div class="dashboard__welcome">
      <h2>哈囉，{{ auth.name || auth.username }}</h2>
      <p>{{ todayText }}</p>
    </div>

    <el-alert v-if="loadError" :title="loadError" type="error" :closable="false" show-icon class="dashboard__alert" />

    <template v-if="hasRecords">
      <div class="dashboard__stats">
        <StatCard icon="fa-solid fa-users" label="今日訪客" :value="todayCount" unit="人" clickable @click="open('/guest/records')" />
        <StatCard v-if="hasApprovals" icon="fa-solid fa-hourglass-half" label="待審核預約" :value="pendingApprovals" unit="筆" tone="purple" clickable @click="open('/guest/approvals')" />
        <StatCard icon="fa-regular fa-clock" label="時間即將結束" :value="endingItems.length" unit="筆" tone="green" clickable @click="open('/guest/records')" />
        <StatCard icon="fa-solid fa-circle-exclamation" label="已超時未離場" :value="overdueItems.length" unit="筆" tone="red" clickable @click="open('/guest/records')" />
      </div>

      <section class="dashboard__panel">
        <h3 class="dashboard__heading">需要注意的訪客</h3>
        <p v-if="!attentionItems.length" class="dashboard__empty">目前沒有超時或即將結束的訪客。</p>
        <ul v-else class="dashboard__list">
          <li v-for="item in attentionItems" :key="item.id">
            <button type="button" class="dashboard__row" @click="openVisitor(item)">
              <el-tag :type="item.overdue ? 'danger' : 'warning'" size="small" disable-transitions>{{ item.overdue ? '已超時' : '即將結束' }}</el-tag>
              <span class="dashboard__name">{{ visitorName(item) }}</span>
              <span class="dashboard__host">→ {{ visitorHost(item) }}</span>
              <span class="dashboard__time">{{ describePlannedLeave(item, now) }}</span>
              <span class="dashboard__ago" :class="{ 'dashboard__ago--overdue': item.overdue }">{{ item.overdue ? describeOverdue(item, now) : describeRemaining(item, now) }}</span>
            </button>
          </li>
        </ul>
      </section>
    </template>

  </div>
</template>

<script setup>
/* *****************************************
File: Dashboard.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-13
Description: 登入後首頁，見 README 7.3、9.1。
Modified: Callum 2026-12-28。改成只放訊息：訪客的即時數字與超時／即將結束名單(有「訪客記錄」權限才顯示)；
功能捷徑拿掉了，入口一律走側邊欄。
***************************************** */

import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { auth } from '../stores/auth';
import { pendingApprovals, guestExpiring } from '../stores/pendingApprovals';
import { request } from '../api/http';
import { fetchVisitSummary } from '../api/guest';
import { describeOverdue, describePlannedLeave, describeRemaining, visitEndTime, visitorHost, visitorName } from '../layouts/expiringText';
import StatCard from './guest/components/StatCard.vue';

const router = useRouter();
const menu = ref([]);
const loadError = ref('');
const todayCount = ref('—');

const todayText = new Date().toLocaleDateString('zh-TW', { year: 'numeric', month: 'long', day: 'numeric', weekday: 'long' });

const leafItems = computed(() => menu.value.flatMap((item) => (item.children?.length ? item.children : [item])));
const hasRecords = computed(() => leafItems.value.some((item) => item.path === '/guest/records'));
const hasApprovals = computed(() => leafItems.value.some((item) => item.path === '/guest/approvals'));

// 名單每分鐘由 stores/pendingApprovals 更新，「已超過幾分鐘」跟著那次更新重算。
const now = ref(Date.now());
watch(guestExpiring, () => { now.value = Date.now(); });
// 超時最久的、最快要結束的排最上面。
const attentionItems = computed(() => [...guestExpiring.value]
  .sort((a, b) => (visitEndTime(a) || 0) - (visitEndTime(b) || 0))
  .map((item) => ({ ...item, overdue: visitEndTime(item) <= now.value })));
const overdueItems = computed(() => attentionItems.value.filter((item) => item.overdue));
const endingItems = computed(() => attentionItems.value.filter((item) => !item.overdue));

function open(path){
  router.push(path);
}
function openVisitor(item){
  router.push({ name: 'guest-records', query: { id: String(item.id), date: item.visit_date } });
}

onMounted(async () => {
  const result = await request('/api/site/config', { headers: { Accept: 'application/json' } });
  if(!result.ok){
    loadError.value = `無法載入首頁內容：${result.message}`;
    return;
  }
  menu.value = result.data?.menu || [];
  if(!hasRecords.value) return;
  const stats = await fetchVisitSummary();
  if(stats.ok) todayCount.value = stats.data.today;
});
</script>

<style scoped>
.dashboard__welcome{
  margin-bottom: 20px;
}
.dashboard__welcome h2{
  margin: 0 0 6px;
}
.dashboard__welcome p{
  margin: 0;
  color: var(--el-text-color-secondary);
}
.dashboard__alert{
  margin-bottom: 16px;
}
.dashboard__stats{
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 16px;
  margin-bottom: 16px;
}
.dashboard__panel{
  padding: 16px 18px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
}
.dashboard__heading{
  margin: 0 0 12px;
  font-size: 15px;
  font-weight: 700;
  color: #111827;
}
.dashboard__empty{
  margin: 0;
  color: #9ca3af;
}
.dashboard__list{
  max-height: 260px;
  padding: 0;
  margin: 0;
  overflow-y: auto;
  list-style: none;
}
.dashboard__row{
  display: flex;
  flex-wrap: wrap;
  gap: 6px 12px;
  align-items: center;
  width: 100%;
  padding: 10px 8px;
  font: inherit;
  text-align: left;
  cursor: pointer;
  background: transparent;
  border: 0;
  border-top: 1px solid #f0f2f5;
  transition: background-color var(--app-transition-duration) var(--app-transition-timing);
}
.dashboard__row:hover{
  background: #f5f8ff;
}
.dashboard__name{
  font-weight: 600;
  color: #111827;
}
.dashboard__host,
.dashboard__time{
  font-size: 13px;
  color: #6b7280;
}
.dashboard__ago{
  margin-left: auto;
  font-size: 13px;
  color: #6b7280;
}
.dashboard__ago--overdue{
  font-weight: 600;
  color: #b42318;
}
</style>
