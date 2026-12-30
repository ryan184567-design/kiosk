<template>
  <div class="plugin-list">
    <LoadErrorAlert v-if="loadError" class="plugin-list__error" :message="loadError" @retry="loadCatalog" />

    <div v-loading="loading" class="plugin-list__cards">
      <article v-for="card in cards" :key="card.id" class="plugin-card">
        <header class="plugin-card__head">
          <h3 class="plugin-card__name">{{ card.name }}</h3>
          <el-tag v-if="!card.entry.is_registered" type="warning">尚未登記</el-tag>
          <el-tag v-else :type="card.entry.is_enabled ? 'success' : 'info'">{{ card.entry.is_enabled ? '啟用中' : '未啟用' }}</el-tag>
        </header>
        <p class="plugin-card__desc">{{ card.description }}</p>
        <p v-if="!card.entry.is_registered" class="plugin-card__desc">這個擴充功能還沒有完成登記，需要工程人員處理後才能啟用。</p>
        <div class="plugin-card__ops">
          <el-button :disabled="!card.entry.is_registered" :aria-label="`設定${card.name}`" @click="openSettings(card)">設定</el-button>
          <el-button
            :type="card.entry.is_enabled ? 'default' : 'primary'"
            :disabled="!card.entry.is_registered"
            :loading="togglingKey === card.id"
            :aria-label="`${card.entry.is_enabled ? '停用' : '啟用'}${card.name}`"
            @click="handleToggle(card, !card.entry.is_enabled)"
          >{{ card.entry.is_enabled ? '停用' : '啟用' }}</el-button>
        </div>
      </article>
    </div>

    <el-empty v-if="!loading && !loadError && cards.length === 0" description="目前沒有可以使用的擴充功能" />

    <el-dialog v-model="settingsVisible" :title="settingsTitle" width="720px" :before-close="handleSettingsClose" @closed="settingsModule = ''">
      <SystemConfigEditor
        v-if="settingsModule"
        ref="editorRef"
        :module="settingsModule"
        :exclude="settingsHidden"
        empty-text="設定欄位要第一次啟用後才會出現。請先按「啟用」，再回到這裡填寫。"
      />
    </el-dialog>
  </div>
</template>

<script setup>
/* *****************************************
File: PluginList.vue
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-13
Description: 外掛管理頁面，見 README 6.10、17.4。列出從 app/Plugins 目錄
與 config/sso.php 掃出來的外掛目錄（見 App\Support\Plugin\PluginRegistry），
可以啟用/停用、並在對話框裡掛一個 SystemConfigEditor 編輯該外掛自己的
設定——跟核心系統環境設定（SystemConfigList.vue）共用同一個元件，只是
scope 到不同的 cfg_module，不用為外掛另外刻一份表單。
Modified: Callum 2026-12-29 改成一個外掛一張卡片，用中文名稱和用途說明，不顯示程式路徑與代碼。
***************************************** */

import { computed, onMounted, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { onBeforeRouteLeave } from 'vue-router';
import SystemConfigEditor from '../../components/SystemConfigEditor.vue';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import { authFetch, isLoggedIn } from '../../stores/auth';
import { pluginMeta } from './pluginLabels';

const catalog = ref([]);
const loading = ref(false);
const loadError = ref('');
const togglingKey = ref('');
const settingsVisible = ref(false);
const settingsModule = ref('');
const settingsTitle = ref('');
const settingsHidden = ref([]);

// 後端依功能分類回傳；畫面上攤平成一個外掛一張卡片。
const cards = computed(() => catalog.value.flatMap((group) => group.entries.map((entry) => ({
  id: `${group.function}:${entry.key}`,
  group,
  entry,
  ...pluginMeta(group, entry),
}))));

async function loadCatalog() {
  loading.value = true;
  loadError.value = '';

  try {
    const res = await authFetch('/api/plugins');
    const body = await res.json();

    if (!body.status) {
      loadError.value = body.error_message || '載入擴充功能目錄失敗';

      return;
    }

    catalog.value = body.data;
  } catch {
    loadError.value = '載入擴充功能目錄失敗，請確認網路後重試';
  } finally {
    loading.value = false;
  }
}

// 啟用／停用按下就生效(Callum 2026-12-28)：先說明後果讓使用者確認。
async function confirmToggle(card, enable) {
  let message = enable ? card.enableText : card.disableText;
  const current = enable && cards.value.find((item) => item.group.function === card.group.function && item.entry.is_enabled && item.id !== card.id);

  if (current) message = `目前啟用中的「${current.name}」會自動停用。${message}`;

  try {
    await ElMessageBox.confirm(message, `${enable ? '啟用' : '停用'}「${card.name}」？`, {
      type: 'warning',
      confirmButtonText: enable ? '確定啟用' : '確定停用',
      cancelButtonText: '取消',
    });

    return true;
  } catch {
    return false;
  }
}

async function handleToggle(card, enable) {
  if (!(await confirmToggle(card, enable))) return;

  togglingKey.value = card.id;

  try {
    const path = `/api/plugins/${card.group.function}/${card.entry.key}/${enable ? 'enable' : 'disable'}`;
    const res = await authFetch(path, { method: enable ? 'POST' : 'PUT' });
    const body = await res.json();

    if (!body.status) {
      ElMessage.error(body.error_message || '操作失敗');

      return;
    }

    ElMessage.success(enable ? '已啟用' : '已停用');
    await loadCatalog();
  } catch {
    ElMessage.error('操作失敗，請確認網路後重試');
  } finally {
    togglingKey.value = '';
  }
}

const editorRef = ref(null);

async function handleSettingsClose(done) {
  if (await (editorRef.value?.confirmDiscard() ?? true)) done();
}

// 視窗開著時按瀏覽器的上一頁，也要提醒。
onBeforeRouteLeave(() => (isLoggedIn() ? (editorRef.value?.confirmDiscard() ?? true) : true));

function openSettings(card) {
  settingsModule.value = card.entry.config_module;
  settingsTitle.value = `${card.name} 設定`;
  settingsHidden.value = card.hiddenFields;
  settingsVisible.value = true;
}

onMounted(loadCatalog);
</script>

<style scoped>
/* 卡片頁不需要整個內容區那麼寬，限寬靠左(和系統環境配置一致)。 */
.plugin-list {
  max-width: 960px;
}

.plugin-list__error {
  margin-bottom: 16px;
}

.plugin-list__cards {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-height: 80px;
}

.plugin-card {
  padding: 20px;
  background: #fff;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
}

.plugin-card__head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  align-items: center;
  justify-content: space-between;
}

.plugin-card__name {
  margin: 0;
  font-size: 17px;
  color: #111827;
}

.plugin-card__desc {
  margin: 8px 0 0;
  font-size: 14px;
  line-height: 1.6;
  color: #6b7280;
}

.plugin-card__ops {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  margin-top: 16px;
}

.plugin-card__ops .el-button + .el-button {
  margin-left: 0;
}
</style>
