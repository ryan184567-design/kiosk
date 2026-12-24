import { ref } from 'vue';
import { fetchGuestBell } from '../api/guest';

export const guestExpiring = ref([]);

export async function refreshGuestExpiring() {
  try {
    const result = await fetchGuestBell();
    if (result.status) {
      guestExpiring.value = result.data;
    }
  } catch (error) {
    console.error('取得訪客到期通知失敗：', error);
  }
}
