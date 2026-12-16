// 伺服器使用的路徑（集中管理，原始碼執行與打包後執行都適用）
//
//   原始碼執行（開發）：node server/index.js     → 本檔位於 server/
//   打包後執行（正式）：node dist/server.mjs     → 所有程式打包成 dist/server.mjs
//
// 兩種情況「程式所在目錄的上一層」都是專案根目錄，.env 與 logs/ 放在根目錄，
// 更新程式時只需替換 dist/，不會動到現場設定與記錄。
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const HERE = path.dirname(fileURLToPath(import.meta.url))

// 打包時由 scripts/build-server.mjs 以 define 設為 true
// eslint-disable-next-line no-undef
export const BUNDLED = typeof __KIOSK_BUNDLED__ !== 'undefined' && __KIOSK_BUNDLED__ === true

/** 專案根目錄（.env、logs/ 所在） */
export const ROOT_DIR = path.resolve(HERE, '..')

/** 現場設定檔 */
export const ENV_FILE = path.join(ROOT_DIR, '.env')

/** 記錄檔目錄 */
export const LOG_DIR = path.join(ROOT_DIR, 'logs')

/** vite build 產生的網頁檔（只有這個目錄會對外提供） */
export const PUBLIC_DIR = path.join(ROOT_DIR, 'dist', 'public')

/** Windows RAW 列印腳本：打包後隨附於 dist/，開發時使用 scripts/windows/ */
export const RAW_PRINT_PS1 = BUNDLED
  ? path.join(HERE, 'raw-print.ps1')
  : path.join(ROOT_DIR, 'scripts', 'windows', 'raw-print.ps1')

/** 本機資料目錄（離線暫存、廣告素材；更新 dist/ 時不會被刪除） */
export const DATA_DIR = path.join(ROOT_DIR, 'data')

/** 離線時暫存、待連線後同步到後端的請求 */
export const OFFLINE_QUEUE_FILE = path.join(DATA_DIR, 'offline-queue.json')

/** 同步到後端時被拒絕（資料錯誤，無法重送）的請求，留存供人工處理 */
export const OFFLINE_FAILED_FILE = path.join(DATA_DIR, 'offline-failed.json')

/** 連線時從後端下載、供離線使用的資料（當日預約單、證件櫃、樓層與公司） */
export const OFFLINE_CACHE_FILE = path.join(DATA_DIR, 'offline-cache.json')

/** 離線期間的本機狀態（離線單號流水號、離線報到、占用的證件櫃、配發的卡號） */
export const OFFLINE_LOCAL_FILE = path.join(DATA_DIR, 'offline-local.json')

/** 廣告素材與播放清單 */
export const ADS_DIR = path.join(DATA_DIR, 'ads')
