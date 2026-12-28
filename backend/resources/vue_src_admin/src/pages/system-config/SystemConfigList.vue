<template>
  <div class="config-list ds__card">
    <el-tabs v-model="activeModule" tab-position="top" :before-leave="confirmDiscard">
      <el-tab-pane v-for="tab in moduleTabs" :key="tab.code" :label="tab.label" :name="tab.code">
        <SystemConfigEditor v-if="activeModule === tab.code" :ref="setEditor" :module="tab.code" />
      </el-tab-pane>
    </el-tabs>
  </div>
</template>

<script setup>
/* *****************************************
File: SystemConfigList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-13
Description: 系統環境設定管理頁面，見 README 17.4。改成橫向分頁（一個
cfg_module 一個分頁），取代舊版的垂直手風琴——這裡只負責「有哪些分頁」，
每個分頁實際的表格／存檔邏輯都交給可複用的 SystemConfigEditor.vue
（見該檔說明，外掛設定畫面也是掛同一個元件）。SSO 相關設定已移出，改到
外掛管理（見 README 6.10、resources/vue_src_admin/src/pages/plugin）
底下的 LDAP／SSO 外掛各自的設定畫面管理，不再跟站臺核心設定混在一起。

分頁清單＝固定的核心分頁（頁面設定）＋功能模組分頁。功能模組只要有
cfg_module 等於模塊代碼的設定項、且該模組已開通，就會自動出現分頁（名稱取
module.json 的 name），不需要改這支檔案。後端用 module_name 標示哪些是功能
模組，外掛（plugin:xxx:yyy）與 sso 沒有 module_name，不會混進這裡。
***************************************** */

import { onMounted, ref } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import SystemConfigEditor from '../../components/SystemConfigEditor.vue';
import { request } from '../../api/http';
import { isLoggedIn } from '../../stores/auth';

const coreTabs = [{ code: 'site_basic', label: '頁面設定' }];

const moduleTabs = ref([...coreTabs]);
const activeModule = ref(coreTabs[0].code);

// 目前分頁的編輯區塊；切分頁會把它整個換掉，沒儲存的內容會消失，所以切換、離開前都先確認(Callum 2026-12-28)。
let editor = null;
function setEditor(instance) {
  if (instance) editor = instance;
}
function confirmDiscard() {
  return editor?.confirmDiscard() ?? true;
}
onBeforeRouteLeave(() => (isLoggedIn() ? confirmDiscard() : true));

onMounted(async () => {
  // 用 request()（Callum 2026-12-24）：連不上、後端回 500 頁面時只會回 { ok: false }，不會丟出沒處理的例外；
  // 讀不到功能模組時維持只有核心分頁，核心分頁照常可用。
  const result = await request('/api/system-configs', { headers: { Accept: 'application/json' } });

  if (!result.ok) {
    console.warn('功能模組設定分頁載入失敗：', result.message);
    return;
  }

  // Map 以 cfg_module 去重；未開通模組的設定項後端本來就不會回傳。
  const modules = new Map(
    (result.data?.items || []).filter((item) => item.module_name).map((item) => [item.cfg_module, item.module_name]),
  );

  moduleTabs.value = [...coreTabs, ...[...modules].map(([code, label]) => ({ code, label }))];
});
</script>

<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
/* 表單頁不需要整個內容區那麼寬，限寬靠左。 */
.config-list {
  max-width: 960px;
}
</style>
