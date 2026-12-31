<template>
  <div>
    <!-- 三張卡片＝依使用狀態篩選 -->
    <div class="ds__stats">
      <StatCard icon="fa-solid fa-address-card" label="全部訪客卡" :value="counts.all" tone="blue" clickable :active="filter === 'all'" @click="filter = 'all'" />
      <StatCard icon="fa-regular fa-circle-check" label="未使用" :value="counts.free" tone="green" clickable :active="filter === 'free'" @click="toggleFilter('free')" />
      <StatCard icon="fa-solid fa-id-card" label="使用中" :value="counts.used" tone="red" clickable :active="filter === 'used'" @click="toggleFilter('used')" />
    </div>
    <section class="ds__card">
      <div class="ds__toolbar">
        <el-input v-model="keyword" class="ds__keyword" placeholder="關鍵字：卡號 / 訪客卡 ID" clearable>
          <template #prefix><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></template>
        </el-input>
        <div class="ds__actions">
          <el-button :loading="loading" @click="load">
            <i v-if="!loading" class="fa-solid fa-rotate ds__icon" aria-hidden="true"></i>重新整理
          </el-button>
          <el-button type="primary" @click="openAdd">
            <i class="fa-solid fa-plus ds__icon" aria-hidden="true"></i>新增訪客卡
          </el-button>
        </div>
      </div>
      <LoadErrorAlert v-if="loadError" class="ds__notice" :message="loadError" @retry="load" />
      <p class="ds__note"><i class="fa-solid fa-circle-info ds__icon" aria-hidden="true"></i>持有人只顯示目前在場的訪客；離場後就不再顯示。</p>
      <LoadErrorAlert v-if="holderError" class="ds__notice" :message="holderError" @retry="loadHolders" />
      <el-table v-loading="loading" :data="pageRows" class="ds__table--clickable is-row-clickable" :empty-text="cards.length ? '沒有符合條件的訪客卡' : '還沒有訪客卡，請按「新增訪客卡」建立'" @row-click="handleRowClick">
        <el-table-column label="卡號" min-width="120">
          <!-- 整列都能點開「修改使用狀態」；卡號做成按鈕，只用鍵盤的人也能打開。 -->
          <template #default="{ row }"><button type="button" class="ds__rowname" :aria-label="`修改卡號 ${row.card_number} 的使用狀態`" @click.stop="openEdit(row)">{{ row.card_number }}</button></template>
        </el-table-column>
        <el-table-column label="訪客卡 ID" min-width="100">
          <template #default="{ row }">{{ row.person_id || '—' }}</template>
        </el-table-column>
        <el-table-column label="狀態" width="90" align="center">
          <template #default="{ row }">
            <el-tag :type="isUsed(row) ? 'danger' : 'success'">{{ isUsed(row) ? '使用中' : '未使用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="啟用日期" min-width="110" align="center">
          <template #default="{ row }">{{ row.reserve_date || '—' }}</template>
        </el-table-column>
        <el-table-column label="持有人" min-width="230">
          <template #default="{ row }">
            <template v-if="holderOf(row)">
              <p class="crd__line">{{ holderOf(row).visitor }}</p>
              <p class="crd__sub">拜訪 {{ holderOf(row).host }}</p>
            </template>
            <span v-else class="crd__sub">{{ emptyHolderText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="預約單號／進場時間" min-width="170">
          <template #default="{ row }">
            <template v-if="holderOf(row)">
              <p class="crd__line"><CopyableNo v-if="row.reservation_id" :value="row.reservation_id" /></p>
              <p class="crd__sub">{{ holderOf(row).checkInAt }}</p>
            </template>
            <!-- 查不到訪客紀錄時，使用中的卡仍顯示卡片自己記的單號 -->
            <p v-else-if="isUsed(row) && row.reservation_id" class="crd__line"><CopyableNo v-if="row.reservation_id" :value="row.reservation_id" /></p>
            <span v-else class="crd__sub">—</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" column-key="actions" width="100" align="center" class-name="ds__control">
          <template #default="{ row }">
            <el-button link type="danger" :disabled="isUsed(row)" :title="isUsed(row) ? '使用中的卡片不能刪除' : ''" :loading="busyId === row.id" @click="handleDelete(row)">
              <i class="fa-regular fa-trash-can ds__icon" aria-hidden="true"></i>刪除
            </el-button>
          </template>
        </el-table-column>
      </el-table>
      <div v-if="visibleCards.length > PAGE_SIZE" class="ds__pager">
        <span>共 {{ visibleCards.length }} 張</span>
        <el-pagination v-model:current-page="page" :page-size="PAGE_SIZE" :total="visibleCards.length" layout="prev, pager, next" />
      </div>
    </section>
    <el-dialog v-model="addVisible" :before-close="confirmCloseAdd" title="新增訪客卡" width="440px" @opened="cardInput?.focus()">
      <el-form ref="addRef" scroll-to-error :model="addForm" :rules="addRules" label-position="top" @submit.prevent="handleAdd">
        <el-form-item label="感應卡號" prop="card_number">
          <el-input ref="cardInput" v-model.trim="addForm.card_number" maxlength="10" inputmode="numeric" placeholder="1～10 位數字" @keyup.enter="handleAdd" />
          <p class="ds__hint">可以直接用讀卡機感應帶入。</p>
        </el-form-item>
        <el-form-item label="訪客卡ID" prop="person_id">
          <el-input v-model.trim="addForm.person_id" maxlength="10" placeholder="未輸入則使用預設，VTOR + 門禁卡ID" @keyup.enter="handleAdd" />
          <p class="ds__hint">純數字則為特殊門禁卡的預設使用樓層</p>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="addVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleAdd">新增</el-button>
      </template>
    </el-dialog>
    <el-dialog v-model="editVisible" :before-close="confirmCloseEdit" title="修改使用狀態" width="440px">
      <el-form ref="editRef" scroll-to-error :model="editForm" :rules="editRules" label-position="top" @submit.prevent="handleEdit">
        <el-form-item label="卡號">{{ editing?.card_number }}</el-form-item>
        <el-form-item label="狀態" prop="status">
          <el-radio-group v-model="editForm.status">
            <el-radio :value="0">未使用</el-radio>
            <el-radio :value="1">使用中</el-radio>
          </el-radio-group>
          <p class="ds__hint">改成「未使用」前，請先確認卡片已經收回。</p>
        </el-form-item>
        <el-form-item v-if="editForm.status === 1" label="啟用日期" prop="reserve_date">
          <el-date-picker v-model="editForm.reserve_date" type="date" value-format="YYYY-MM-DD" placeholder="選擇日期" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="editVisible = false">取消</el-button>
        <el-button type="primary" :loading="saving" @click="handleEdit">儲存</el-button>
      </template>
    </el-dialog>
  </div>
</template>
<script setup>
/* *****************************************
File: CardList.vue
Author: Callum
Date: 2026-11-27
Description: 門禁設定「訪客卡號設定」：訪客卡的統計、篩選、新增、修改使用狀態（點列表任一列）、刪除。沒有設計稿，依現有 API 規劃。
             2026-11-30 加上持有人。2026-12-01 改用卡片 API 的 reservation_id 對照在場訪客紀錄(不用再逐筆查詳細資料)。
***************************************** */
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import CopyableNo from '../../components/CopyableNo.vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { createCard, deleteCard, fetchCards, updateCard } from '../../api/access';
import { fetchVisitRecords } from '../../api/guest';
import LoadErrorAlert from '../guest/components/LoadErrorAlert.vue';
import StatCard from '../guest/components/StatCard.vue';
import { formatClock, formatDate, todayString } from '../guest/format';
import { useDiscardGuard } from '../../components/useDiscardGuard';
const PAGE_SIZE = 10;
const STATUS_USED = 1;
const cards = ref([]);
const loading = ref(false);
const loadError = ref('');
const keyword = ref('');
const filter = ref('all'); // 'all'、'free'、'used'
const page = ref(1);
const busyId = ref(null);
const isUsed = (card) => Number(card.status) === STATUS_USED;
const counts = computed(() => {
  const used = cards.value.filter(isUsed).length;
  return { all: cards.value.length, free: cards.value.length - used, used };
});
const visibleCards = computed(() => {
  const text = keyword.value.trim().toLowerCase();
  return cards.value.filter((card) => {
    if(filter.value !== 'all' && isUsed(card) !== (filter.value === 'used')) return false;
    return !text || [card.card_number, card.person_id].some((v) => String(v ?? '').toLowerCase().includes(text));
  });
});
const pageRows = computed(() => visibleCards.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE));
watch([keyword, filter], () => { page.value = 1; });
// 刪除或篩選後目前頁超出範圍時，退回最後一頁。
watch(() => visibleCards.value.length, (total) => { page.value = Math.min(page.value, Math.max(1, Math.ceil(total / PAGE_SIZE))); });
function toggleFilter(key){
  filter.value = filter.value === key ? 'all' : key;
}
// ── 持有人 ──
const CHECKED_IN = 40;
const holders = ref(new Map()); // 預約單號 → 在場訪客
const holderLoading = ref(false);
const holderError = ref('');
let holderTicket = 0; // 連按重新整理時只採用最後一次的結果
// 姓名：有留存證件時用證件姓名（報到代表人，後端 2026-12-24 起為明文），沒有時用預約填的第一位來訪者；
// 多人時第一位訪客不一定是代表人，所以只有一位時才附公司名稱。
function toHolder(record){
  const guest = record.guests?.[0];
  const name = record.id_name || guest?.name || '—';
  const multiple = Number(record.guest_count) > 1;
  const company = !multiple && guest?.company_name ? `(${guest.company_name})` : '';
  return{
    visitor: `${name}${company}${multiple ? ` 等 ${record.guest_count} 人` : ''}`,
    host: `${record.company_name || '—'}${record.floor ? ` ${record.floor}F` : ''}`,
    checkInAt: record.check_in_at ? `${formatDate(record.check_in_at)} ${formatClock(record.check_in_at)}` : '—',
  };
}
async function loadHolders(){
  const ticket = ++holderTicket;
  holderLoading.value = true;
  holderError.value = '';
  const list = await fetchVisitRecords({ status: CHECKED_IN, per_page: -1 });
  if(ticket !== holderTicket) return;
  const rows = list.ok ? list.data.items : [];
  holders.value = new Map(rows.map((r) => [r.reservation_id, toHolder(r)]));
  holderError.value = list.ok ? '' : `持有人資料載入失敗：${list.message}`;
  holderLoading.value = false;
}
const holderOf = (card) => (card.reservation_id ? holders.value.get(card.reservation_id) : undefined);
function emptyHolderText(card){
  if(holderLoading.value) return '讀取中…';
  if(!isUsed(card)) return '—';
  return holderError.value ? '無法讀取' : '查不到在場訪客';
}
async function load(){
  loading.value = true;
  loadError.value = '';
  loadHolders(); // 不等它，卡片列表先顯示
  const result = await fetchCards();
  loading.value = false;
  if(result.ok) cards.value = result.data.items || [];
  else loadError.value = `訪客卡載入失敗：${result.message}`;
  return result;
}
const saving = ref(false);
// ── 新增 ──
const addVisible = ref(false);
const addRef = ref(null);
const cardInput = ref(null);
const addForm = reactive({ card_number: '', person_id: '' });
// 後端用整數處理卡號，開頭的 0 會被去掉，所以比對重複時用數值比。
const sameCard = (a, b) => Number(a) === Number(b);
const addRules = {
  card_number: [
    { required: true, message: '請輸入卡號', trigger: 'blur' },
    { pattern: /^\d{1,10}$/, message: '卡號只能是 1～10 位數字', trigger: 'blur' },
    {
      validator: (_r, v, done) => {
        if(!/^\d{1,10}$/.test(v || '')) return done();
        // 後端遇到重複卡號會回 500，在這裡先擋。
        return done(cards.value.some((c) => sameCard(c.card_number, v)) ? new Error('這張卡已經新增過了') : undefined);
      },
      trigger: 'blur',
    },
  ],
  person_id: [
    { required: false, message: '請輸入訪客卡ID', trigger: 'blur' },
    { pattern: /^[a-zA-Z0-9]+$/, message: '訪客卡ID只能包含英文和數字', trigger: 'blur' },
    {
      validator: (_r, v, done) => {
        if (!v || !/^[a-zA-Z0-9]+$/.test(v)) return done();
        const exists = cards.value.some((c) =>
            String(c.person_id || '').toLowerCase() === String(v).toLowerCase()
        );
        return done(
            exists ? new Error('這個訪客卡 ID 已經新增過了') : undefined
        );
        },
        trigger: 'blur',
    },
  ],
};
async function openAdd(){
  addForm.card_number = '';
  addForm.person_id = '';
  addVisible.value = true;
  await nextTick();
  addRef.value?.clearValidate();
}
async function handleAdd(){
  if(saving.value) return;
  saving.value = true;
  try{
    const latest = await load();
    if(!latest.ok){
      ElMessage.error(`無法確認目前的卡片資料：${latest.message}`);
      return;
    }
    if(!(await addRef.value.validate().catch(() => false))) return;
    const result = await createCard(addForm.card_number, addForm.person_id);
    if(!result.ok){
      ElMessage.error(result.message);
      return;
    }
    addVisible.value = false;
    ElMessage.success(`已新增訪客卡 ${addForm.card_number}`);
    await load();
  }finally{
    saving.value = false;
  }
}
// ── 修改狀態 ──
const editVisible = ref(false);
const editing = ref(null);
const editRef = ref(null);
const editForm = reactive({ status: 0, reserve_date: '' });
const editRules = {
  reserve_date: [{ required: true, message: '請選擇啟用日期', trigger: 'change' }],
};
// 點列表任一列開啟編輯；「操作」欄是刪除，點到旁邊的空白不開，免得按偏了跳出視窗。
// 在表格上拖曳選取文字(例如要複製內容)時也不開。
function handleRowClick(row, column){
  if(column?.columnKey === 'actions') return;
  if(window.getSelection()?.toString()) return;
  openEdit(row);
}
async function openEdit(row){
  editing.value = row;
  editForm.status = Number(row.status);
  editForm.reserve_date = row.reserve_date || todayString();
  editVisible.value = true;
  await nextTick();
  editRef.value?.clearValidate();
}
async function handleEdit(){
  if(saving.value) return;
  if(editForm.status === STATUS_USED && !(await editRef.value.validate().catch(() => false))) return;
  saving.value = true;
  const result = await updateCard(editing.value.id, {
    status: editForm.status,
    reserve_date: editForm.status === STATUS_USED ? editForm.reserve_date : null,
  });
  saving.value = false;
  if(!result.ok){
    ElMessage.error(result.message);
    return;
  }
  editVisible.value = false;
  ElMessage.success(`已更新訪客卡 ${editing.value.card_number}`);
  await load();
}
// ── 刪除 ──
async function handleDelete(row){
  const confirmed = await ElMessageBox.confirm(`確定要刪除訪客卡 ${row.card_number} 嗎？`, '刪除訪客卡', { confirmButtonText: '刪除', cancelButtonText: '取消', type: 'warning' })
    .then(() => true, () => false);
  if(!confirmed) return;
  busyId.value = row.id;
  try{
    // 確認期間可能剛被訪客領走，先抓最新狀態。
    const latest = await load();
    if(!latest.ok){
      ElMessage.error(`無法確認目前狀態：${latest.message}`);
      return;
    }
    const current = cards.value.find((c) => c.id === row.id);
    if(!current){
      ElMessage.warning(`訪客卡 ${row.card_number} 已經被刪除`);
      return;
    }
    if(isUsed(current)){
      ElMessage.warning(`訪客卡 ${row.card_number} 剛剛被使用了，不能刪除`);
      return;
    }
    const result = await deleteCard(row.id);
    if(!result.ok){
      ElMessage.error(result.message);
      return;
    }
    // 後端回成功不代表真的刪掉了，重新抓清單確認。
    const after = await load();
    if(after.ok && cards.value.some((c) => c.id === row.id)){
      ElMessage.error(`系統回報成功，但訪客卡 ${row.card_number} 沒有被刪除，請聯絡系統管理員`);
      return;
    }
    ElMessage.success(`已刪除訪客卡 ${row.card_number}`);
  }finally{
    busyId.value = null;
  }
}
onMounted(load);
// 點背景／Esc 關閉時，改過內容才詢問(規則見 useDiscardGuard)。
const confirmCloseAdd = useDiscardGuard(() => addVisible.value, () => addForm, { busy: () => saving.value });
const confirmCloseEdit = useDiscardGuard(() => editVisible.value, () => editForm, { busy: () => saving.value });
</script>
<style scoped src="../data-setting/data-setting.css"></style>
<style scoped>
.crd__line,.crd__sub{
  margin: 0;
  line-height: 1.5;
}
.crd__sub{
  font-size: 12px;
  color: #6b7280;
}
</style>